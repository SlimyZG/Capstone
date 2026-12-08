import { useState, useEffect, useCallback, useMemo } from 'react';
import {
  Tag,
  Plus,
  Edit3,
  Power,
  ShieldCheck,
  Search,
  AlertCircle,
  CheckCircle2,
  X,
  History,
  Info,
} from 'lucide-react';
import api from '../api';
import { useAuth } from '../contexts/AuthContext';
import PageHeader from '../components/PageHeader';
import PriorityBadge from '../components/PriorityBadge';
import EmptyState from '../components/EmptyState';

const PRIORITY_OPTIONS = [
  { value: 'low', label: 'Low' },
  { value: 'medium', label: 'Medium' },
  { value: 'high', label: 'High' },
  { value: 'critical', label: 'Critical' },
];

const CATEGORY_OPTIONS = [
  'IT and Technology',
  'Academic Concerns',
  'Non-Academic Concerns',
  'Other / Needs Review',
];

const PriorityTermsManagement = () => {
  const { user } = useAuth();
  const isDean = user?.role === 'dean';
  const apiPrefix = isDean ? '/dean/priority-terms' : '/dept-staff/priority-terms';
  const dashboardPath = isDean ? '/dean' : '/dept-staff';

  const [scope, setScope] = useState(null);
  const [terms, setTerms] = useState([]);
  const [auditLogs, setAuditLogs] = useState([]);
  const [loading, setLoading] = useState(true);
  const [searchQuery, setSearchQuery] = useState('');
  const [priorityFilter, setPriorityFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('all'); // all | active | inactive
  const [showAuditPanel, setShowAuditPanel] = useState(false);

  const [showModal, setShowModal] = useState(false);
  const [editingTerm, setEditingTerm] = useState(null);
  const [formData, setFormData] = useState({
    term: '',
    issue_category: '',
    recommended_priority: 'high',
    description: '',
    is_active: true,
  });
  const [submitting, setSubmitting] = useState(false);
  const [togglingId, setTogglingId] = useState(null);
  const [errorMsg, setErrorMsg] = useState('');
  const [successMsg, setSuccessMsg] = useState('');

  const fetchTerms = useCallback(async () => {
    setLoading(true);
    setErrorMsg('');
    try {
      const res = await api.get(apiPrefix);
      setScope(res.data?.scope || null);
      setTerms(res.data?.terms || []);
      setAuditLogs(res.data?.audit_logs || []);
    } catch (err) {
      setErrorMsg(
        err.response?.data?.message || 'Unable to load configured priority terminology.'
      );
    } finally {
      setLoading(false);
    }
  }, [apiPrefix]);

  useEffect(() => {
    fetchTerms();
  }, [fetchTerms]);

  const openCreateModal = () => {
    setEditingTerm(null);
    setFormData({
      term: '',
      issue_category: '',
      recommended_priority: 'high',
      description: '',
      is_active: true,
    });
    setErrorMsg('');
    setShowModal(true);
  };

  const openEditModal = (termItem) => {
    setEditingTerm(termItem);
    setFormData({
      term: termItem.term || '',
      issue_category: termItem.issue_category || '',
      recommended_priority: termItem.recommended_priority || 'medium',
      description: termItem.description || '',
      is_active: Boolean(termItem.is_active),
    });
    setErrorMsg('');
    setShowModal(true);
  };

  const handleSubmit = async (e) => {
    e.preventDefault();
    setErrorMsg('');
    setSuccessMsg('');
    setSubmitting(true);

    const payload = {
      term: formData.term.trim(),
      issue_category: formData.issue_category || null,
      recommended_priority: formData.recommended_priority,
      description: formData.description.trim() || null,
      is_active: formData.is_active,
    };

    try {
      if (editingTerm) {
        const res = await api.put(`${apiPrefix}/${editingTerm.id}`, payload);
        setSuccessMsg(res.data?.message || 'Priority term updated successfully.');
      } else {
        const res = await api.post(apiPrefix, payload);
        setSuccessMsg(res.data?.message || 'Priority term added successfully.');
      }
      setShowModal(false);
      fetchTerms();
    } catch (err) {
      const apiErrors = err.response?.data?.errors;
      const firstErr = apiErrors ? Object.values(apiErrors)[0]?.[0] : null;
      setErrorMsg(firstErr || err.response?.data?.message || 'Failed to save priority term.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleToggle = async (termItem) => {
    setTogglingId(termItem.id);
    setErrorMsg('');
    setSuccessMsg('');
    try {
      const res = await api.patch(`${apiPrefix}/${termItem.id}/toggle`);
      setSuccessMsg(res.data?.message || 'Priority term status updated.');
      fetchTerms();
    } catch (err) {
      setErrorMsg(err.response?.data?.message || 'Failed to update priority term status.');
    } finally {
      setTogglingId(null);
    }
  };

  const filteredTerms = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    return terms.filter((t) => {
      if (priorityFilter && t.recommended_priority !== priorityFilter) return false;
      if (statusFilter === 'active' && !t.is_active) return false;
      if (statusFilter === 'inactive' && t.is_active) return false;
      if (q) {
        const matchTerm = (t.term || '').toLowerCase().includes(q);
        const matchDesc = (t.description || '').toLowerCase().includes(q);
        const matchCat = (t.issue_category || '').toLowerCase().includes(q);
        if (!matchTerm && !matchDesc && !matchCat) return false;
      }
      return true;
    });
  }, [terms, searchQuery, priorityFilter, statusFilter]);

  const activeCount = useMemo(() => terms.filter((t) => t.is_active).length, [terms]);

  return (
    <div className="space-y-6 pb-10">
      <PageHeader
        category={isDean ? 'Academic Unit AI Governance' : 'Department AI Governance'}
        title="Priority Terminology Management"
        subtitle="Manage domain-specific terms and phrases that supplement AI contextual priority recommendations within your authorized scope."
        breadcrumbs={[
          { label: 'Dashboard', path: dashboardPath },
          { label: 'Priority Terms' },
        ]}
        actions={
          <div className="flex items-center gap-2 flex-wrap">
            <button
              type="button"
              onClick={() => setShowAuditPanel((prev) => !prev)}
              className="btn-secondary text-xs py-2 px-3 inline-flex items-center gap-1.5"
            >
              <History size={14} />
              <span>{showAuditPanel ? 'Hide Audit Log' : `Audit Log (${auditLogs.length})`}</span>
            </button>
            <button
              type="button"
              onClick={openCreateModal}
              className="btn-dark text-xs py-2 px-3.5 inline-flex items-center gap-1.5"
            >
              <Plus size={14} />
              <span>Add Priority Term</span>
            </button>
          </div>
        }
      />

      {/* Governance & Contextual AI Safeguards Banner */}
      <div className="p-4 rounded-xl bg-blue-50/80 border border-blue-200 text-xs text-slate-800 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div className="flex items-start gap-2.5">
          <ShieldCheck size={18} className="text-[#1e3a8a] shrink-0 mt-0.5" />
          <div className="space-y-0.5">
            <div className="font-bold text-[#1e3a8a]">
              Authorized Scope:{' '}
              <span>{scope?.scope_label || (isDean ? 'Assigned Academic Unit' : 'Assigned Department')}</span>
            </div>
            <p className="text-slate-600 leading-relaxed">
              Configured terms supplement Gemini&apos;s contextual analysis. Matching phrases never
              bypass sentence context, negation (e.g., &ldquo;nobody was injured&rdquo;), or resolved
              status, and cannot force a keyword-only Critical classification.
            </p>
          </div>
        </div>
        <div className="shrink-0 flex items-center gap-2 text-[11px] font-bold">
          <span className="px-2.5 py-1 rounded-full bg-white border border-blue-200 text-[#1e3a8a]">
            {activeCount} Active / {terms.length} Total
          </span>
        </div>
      </div>

      {successMsg && (
        <div className="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs flex items-center justify-between gap-2">
          <div className="flex items-center gap-2 font-semibold">
            <CheckCircle2 size={15} className="text-emerald-600 shrink-0" />
            <span>{successMsg}</span>
          </div>
          <button type="button" onClick={() => setSuccessMsg('')} className="text-emerald-600">
            <X size={14} />
          </button>
        </div>
      )}

      {errorMsg && !showModal && (
        <div className="p-3.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center justify-between gap-2">
          <div className="flex items-center gap-2 font-semibold">
            <AlertCircle size={15} className="text-rose-600 shrink-0" />
            <span>{errorMsg}</span>
          </div>
          <button type="button" onClick={() => setErrorMsg('')} className="text-rose-600">
            <X size={14} />
          </button>
        </div>
      )}

      {/* Audit History Drawer */}
      {showAuditPanel && (
        <div className="card p-5 bg-white border border-slate-200 space-y-3">
          <div className="flex items-center justify-between">
            <h2 className="text-sm font-bold text-slate-900 flex items-center gap-2">
              <History size={16} className="text-[#1e3a8a]" />
              <span>Priority Terminology Audit History</span>
            </h2>
            <button
              type="button"
              onClick={() => setShowAuditPanel(false)}
              className="text-xs font-semibold text-slate-500 hover:text-slate-700"
            >
              Close
            </button>
          </div>
          {auditLogs.length === 0 ? (
            <p className="text-xs text-slate-500 py-2">No terminology changes recorded yet.</p>
          ) : (
            <div className="divide-y divide-slate-100 max-h-60 overflow-y-auto text-xs">
              {auditLogs.map((log) => (
                <div key={log.id} className="py-2.5 flex items-center justify-between gap-3">
                  <div>
                    <span className="font-bold text-slate-900 capitalize">{log.action}</span>{' '}
                    <span className="text-slate-600">
                      term{' '}
                      <strong className="text-slate-800">
                        &ldquo;{log.priority_term?.term || log.new_values?.term || `#${log.priority_term_id}`}&rdquo;
                      </strong>
                    </span>
                    <span className="text-slate-400 ml-1.5">
                      by {log.performed_by_name || 'Authorized User'} ({log.performed_by_role || 'staff'})
                    </span>
                  </div>
                  <span className="text-[11px] text-slate-400 shrink-0">
                    {log.created_at ? new Date(log.created_at).toLocaleString() : '—'}
                  </span>
                </div>
              ))}
            </div>
          )}
        </div>
      )}

      {/* Terms Table Card */}
      <div className="card overflow-hidden">
        <div className="p-4 sm:p-5 border-b border-slate-200 bg-slate-50/50 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
          <div className="relative lg:col-span-2">
            <Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
            <input
              type="text"
              placeholder="Search term, phrase, category, or description..."
              className="input-field pl-9 text-xs"
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
            />
          </div>
          <select
            className="input-field text-xs bg-white"
            value={priorityFilter}
            onChange={(e) => setPriorityFilter(e.target.value)}
          >
            <option value="">All Recommended Priorities</option>
            {PRIORITY_OPTIONS.map((p) => (
              <option key={p.value} value={p.value}>
                {p.label} Priority
              </option>
            ))}
          </select>
          <select
            className="input-field text-xs bg-white"
            value={statusFilter}
            onChange={(e) => setStatusFilter(e.target.value)}
          >
            <option value="all">All Statuses</option>
            <option value="active">Active Only</option>
            <option value="inactive">Inactive Only</option>
          </select>
        </div>

        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="text-[11px] uppercase text-slate-500 font-bold tracking-wider bg-slate-50 border-b border-slate-200">
              <tr>
                <th className="px-5 py-3.5">Term / Phrase</th>
                <th className="px-5 py-3.5">Category</th>
                <th className="px-5 py-3.5">Recommended Priority</th>
                <th className="px-5 py-3.5">Status</th>
                <th className="px-5 py-3.5">Updated</th>
                <th className="px-5 py-3.5 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {loading ? (
                <tr>
                  <td colSpan="6" className="px-6 py-12 text-center text-slate-400 text-xs">
                    Loading priority terms...
                  </td>
                </tr>
              ) : filteredTerms.length === 0 ? (
                <tr>
                  <td colSpan="6" className="p-0">
                    <EmptyState
                      icon={Tag}
                      title="No priority terms configured"
                      description={
                        searchQuery || priorityFilter || statusFilter !== 'all'
                          ? 'No terms match your current filters.'
                          : 'Add domain-specific terms or phrases to guide contextual AI priority assessment for your scope.'
                      }
                      className="border-0 shadow-none py-12"
                    />
                  </td>
                </tr>
              ) : (
                filteredTerms.map((item) => (
                  <tr key={item.id} className="hover:bg-slate-50/80 transition-colors">
                    <td className="px-5 py-4">
                      <div className="font-bold text-slate-900 text-xs">{item.term}</div>
                      {item.description && (
                        <div className="text-[11px] text-slate-500 mt-0.5 max-w-md">
                          {item.description}
                        </div>
                      )}
                    </td>
                    <td className="px-5 py-4 text-xs text-slate-600 whitespace-nowrap">
                      {item.issue_category || <span className="text-slate-400">Any Category</span>}
                    </td>
                    <td className="px-5 py-4 whitespace-nowrap">
                      <PriorityBadge priority={item.recommended_priority} size="xs" />
                    </td>
                    <td className="px-5 py-4 whitespace-nowrap">
                      <span
                        className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold ${
                          item.is_active
                            ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                            : 'bg-slate-100 text-slate-600 border border-slate-200'
                        }`}
                      >
                        {item.is_active ? 'Active' : 'Inactive'}
                      </span>
                    </td>
                    <td className="px-5 py-4 text-xs text-slate-500 whitespace-nowrap">
                      <div>{item.updater?.name || item.creator?.name || '—'}</div>
                      <div className="text-[10px] text-slate-400">
                        {item.updated_at ? new Date(item.updated_at).toLocaleDateString() : '—'}
                      </div>
                    </td>
                    <td className="px-5 py-4 whitespace-nowrap text-right">
                      <div className="inline-flex items-center gap-1.5">
                        <button
                          type="button"
                          onClick={() => openEditModal(item)}
                          className="px-2.5 py-1 rounded-lg border border-slate-200 bg-white text-slate-700 hover:bg-slate-50 text-xs font-semibold inline-flex items-center gap-1"
                        >
                          <Edit3 size={12} />
                          <span>Edit</span>
                        </button>
                        <button
                          type="button"
                          onClick={() => handleToggle(item)}
                          disabled={togglingId === item.id}
                          className={`px-2.5 py-1 rounded-lg border text-xs font-semibold inline-flex items-center gap-1 ${
                            item.is_active
                              ? 'border-amber-200 bg-amber-50 text-amber-800 hover:bg-amber-100'
                              : 'border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100'
                          }`}
                        >
                          <Power size={12} />
                          <span>{item.is_active ? 'Deactivate' : 'Activate'}</span>
                        </button>
                      </div>
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </div>

      {/* Add / Edit Priority Term Modal */}
      {showModal && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4">
          <div className="bg-white rounded-xl shadow-lg border border-slate-200 max-w-md w-full p-6 animate-in fade-in zoom-in-95 duration-150">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
              <h3 className="text-base font-bold text-slate-900">
                {editingTerm ? 'Edit Priority Term' : 'Add Priority Term'}
              </h3>
              <button
                type="button"
                onClick={() => setShowModal(false)}
                className="text-slate-400 hover:text-slate-600"
              >
                <X size={18} />
              </button>
            </div>

            {errorMsg && (
              <div className="p-3 bg-rose-50 border border-rose-200 text-rose-700 text-xs rounded-lg mb-4 flex items-center gap-1.5">
                <AlertCircle size={14} className="shrink-0" />
                <span>{errorMsg}</span>
              </div>
            )}

            <form onSubmit={handleSubmit} className="space-y-3.5">
              <div>
                <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                  Term or Phrase <span className="text-red-500">*</span>
                </label>
                <input
                  type="text"
                  required
                  minLength={2}
                  maxLength={120}
                  placeholder="e.g. exposed live cable, lab server offline"
                  className="input-field text-xs"
                  value={formData.term}
                  onChange={(e) => setFormData((prev) => ({ ...prev, term: e.target.value }))}
                />
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                    Recommended Priority <span className="text-red-500">*</span>
                  </label>
                  <select
                    required
                    className="input-field text-xs"
                    value={formData.recommended_priority}
                    onChange={(e) =>
                      setFormData((prev) => ({ ...prev, recommended_priority: e.target.value }))
                    }
                  >
                    {PRIORITY_OPTIONS.map((p) => (
                      <option key={p.value} value={p.value}>
                        {p.label}
                      </option>
                    ))}
                  </select>
                </div>

                <div>
                  <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                    Category (Optional)
                  </label>
                  <select
                    className="input-field text-xs"
                    value={formData.issue_category}
                    onChange={(e) =>
                      setFormData((prev) => ({ ...prev, issue_category: e.target.value }))
                    }
                  >
                    <option value="">Any Category</option>
                    {CATEGORY_OPTIONS.map((c) => (
                      <option key={c} value={c}>
                        {c}
                      </option>
                    ))}
                  </select>
                </div>
              </div>

              <div>
                <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                  Explanation / Contextual Guidance (Optional)
                </label>
                <textarea
                  rows={3}
                  maxLength={500}
                  placeholder="Explain when this term indicates elevated priority for your unit or department..."
                  className="input-field text-xs"
                  value={formData.description}
                  onChange={(e) =>
                    setFormData((prev) => ({ ...prev, description: e.target.value }))
                  }
                />
              </div>

              <div className="p-2.5 rounded-lg bg-slate-50 border border-slate-200 text-[11px] text-slate-600 flex items-start gap-2">
                <Info size={14} className="text-blue-600 shrink-0 mt-0.5" />
                <span>
                  This term applies only to <strong>{scope?.scope_label || 'your assigned scope'}</strong>{' '}
                  and supplements contextual AI analysis without overriding negation or resolved context.
                </span>
              </div>

              <div className="flex justify-end gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => setShowModal(false)}
                  className="btn-secondary text-xs"
                >
                  Cancel
                </button>
                <button type="submit" disabled={submitting} className="btn-dark text-xs">
                  {submitting ? 'Saving...' : editingTerm ? 'Save Changes' : 'Add Term'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
};

export default PriorityTermsManagement;
