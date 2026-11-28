<?php

namespace App\Jobs;

use App\Models\Concern;
use App\Notifications\ConcernWorkflowNotification;
use App\Services\GeminiSentimentService;
use App\Services\LocalSentimentService;
use App\Services\RecurrenceDetectionService;
use App\Services\ResolutionPredictionService;
use App\Support\SummaryTextHelper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Asynchronous / Post-Response Gemini AI Enrichment Job for Student Concerns.
 *
 * Safely upgrades a saved concern's baseline LocalSentimentService classification,
 * sentiment, priority, and summary using GeminiSentimentService without blocking
 * the student's HTTP submission response.
 *
 * Guarantees:
 * - Never loses a concern if Gemini fails (baseline LocalSentimentService values are already saved).
 * - Never overwrites a manually overridden priority (is_priority_overridden).
 * - Never logs API keys, student names, IDs, emails, or full concern descriptions.
 */
class AnalyzeConcernAiJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $concernId;

    public function __construct(int $concernId)
    {
        $this->concernId = $concernId;
    }

    public function handle(
        GeminiSentimentService $geminiService,
        LocalSentimentService $localService,
        RecurrenceDetectionService $recurrenceService
    ): void {
        $startHr = hrtime(true);

        $concern = Concern::where('concern_id', $this->concernId)->first();
        if (!$concern) {
            return;
        }

        try {
            $workflowType = $concern->workflow_type ?? 'non_academic';
            $localResult = $localService->analyzeConcern((string) $concern->title, (string) $concern->description, $workflowType);
            $geminiResult = $geminiService->analyzeConcern((string) $concern->title, (string) $concern->description, $workflowType);

            $sentimentScore            = $geminiResult['sentiment_score'] ?? $localResult['sentiment_score'];
            $sentimentLabel            = $geminiResult['sentiment_label'] ?? $localResult['sentiment_label'];
            $aiPriority                = $geminiResult['priority_suggestion'] ?? $localResult['priority_suggestion'];
            $aiPriorityExplanation     = $geminiResult['priority_explanation'] ?? $localResult['priority_explanation'];
            $issueCategory             = $geminiResult['issue_category'] ?? $localResult['issue_category'];
            $issueSubcategory          = isset($geminiResult['issue_category'])
                ? ($geminiResult['issue_subcategory'] ?? null)
                : $localResult['issue_subcategory'];
            $classificationExplanation = $geminiResult['classification_explanation'] ?? $localResult['classification_explanation'];
            $classificationConfidence  = $geminiResult['classification_confidence'] ?? $localResult['classification_confidence'];
            $rawGeminiSummary          = isset($geminiResult['summary']) && is_string($geminiResult['summary'])
                ? trim($geminiResult['summary'])
                : '';
            $hasGeminiSummary          = $rawGeminiSummary !== ''
                && !SummaryTextHelper::isVerbatimOrNearCopy($rawGeminiSummary, (string) $concern->description);
            $aiSummary                 = $hasGeminiSummary ? $rawGeminiSummary : $localResult['summary'];
            $tokensUsed                = $hasGeminiSummary ? (int) ($geminiResult['api_tokens_used'] ?? 0) : 0;

            $updateData = [
                'sentiment_score'            => $sentimentScore,
                'sentiment_label'            => $sentimentLabel,
                'ai_priority'                => $aiPriority,
                'ai_priority_explanation'    => $aiPriorityExplanation,
                'issue_category'             => $issueCategory,
                'issue_subcategory'          => $issueSubcategory,
                'classification_explanation' => $classificationExplanation,
                'classification_confidence'  => $classificationConfidence,
                'ai_summary'                 => $aiSummary,
                'ai_status'                  => 'complete',
            ];

            if (!$concern->is_priority_overridden) {
                $updateData['priority'] = $aiPriority;
            }

            $concern->update($updateData);

            // Update the most recent sentiment_logs row for this concern or insert one if absent
            $existingLog = DB::table('sentiment_logs')
                ->where('concern_id', $concern->concern_id)
                ->orderByDesc('id')
                ->first();

            if ($existingLog) {
                DB::table('sentiment_logs')
                    ->where('id', $existingLog->id)
                    ->update([
                        'sentiment_score'     => $sentimentScore,
                        'sentiment_label'     => $sentimentLabel,
                        'priority_suggestion' => $aiPriority,
                        'ai_summary'          => $aiSummary,
                        'api_tokens_used'     => $tokensUsed,
                        'analyzed_at'         => now(),
                        'updated_at'          => now(),
                    ]);
            } else {
                DB::table('sentiment_logs')->insert([
                    'concern_id'          => $concern->concern_id,
                    'raw_text_analyzed'   => "Title: {$concern->title}\nDescription: {$concern->description}",
                    'sentiment_score'     => $sentimentScore,
                    'sentiment_label'     => $sentimentLabel,
                    'priority_suggestion' => $aiPriority,
                    'ai_summary'          => $aiSummary,
                    'api_tokens_used'     => $tokensUsed,
                    'analyzed_at'         => now(),
                    'created_at'          => now(),
                    'updated_at'          => now(),
                ]);
            }

            $fresh = $concern->fresh();
            if ($fresh) {
                try {
                    $recurrenceService->processConcern($fresh);
                } catch (\Throwable $re) {
                    Log::warning('Async recurrence update warning: ' . $re->getMessage());
                }

                $freshAfterRecurrence = $fresh->fresh();
                if ($freshAfterRecurrence && $freshAfterRecurrence->priority === 'critical') {
                    try {
                        ConcernWorkflowNotification::sendCriticalConcernNotification($freshAfterRecurrence, 'Async AI Analysis');
                    } catch (\Throwable $ce) {
                        Log::warning('Async critical notification warning: ' . $ce->getMessage());
                    }
                }
            }

            ResolutionPredictionService::flushCache();

            $geminiMetrics = $geminiService->getLastCallMetrics();
            Log::info('SCMS async concern AI analysis completed.', [
                'concern_id'       => $concern->concern_id,
                'model'            => $geminiMetrics['model'] ?? config('services.gemini.model'),
                'gemini_attempted' => (bool) ($geminiMetrics['attempted'] ?? false),
                'gemini_succeeded' => $hasGeminiSummary,
                'tokens_used'      => $tokensUsed,
                'gemini_ms'        => (float) ($geminiMetrics['elapsed_ms'] ?? 0.0),
                'total_job_ms'     => round((hrtime(true) - $startHr) / 1e6, 2),
            ]);
        } catch (\Throwable $e) {
            Log::error('Async concern AI analysis failed.', [
                'concern_id' => $concern->concern_id,
                'exception'  => class_basename($e),
            ]);
            // Ensure concern remains usable with its local baseline summary
            if (empty($concern->ai_summary)) {
                $concern->update(['ai_status' => 'failed']);
            } else {
                $concern->update(['ai_status' => 'complete']);
            }
        }
    }
}
