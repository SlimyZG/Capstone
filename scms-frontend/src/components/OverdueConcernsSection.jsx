import { useState, useEffect, useCallback } from 'react';
import { Link } from 'react-router-dom';
import { Clock, AlertTriangle, ArrowUpRight, Filter, RefreshCw } from 'lucide-react';
import api from '../api';
import PriorityBadge from './PriorityBadge';
import StatusBadge from './StatusBadge';

const OverdueConcernsSection = ({
  endpoint,
  detailPrefix,
  title = 'Overdue & SLA-Escalated Concerns',
  subtitle = 'Unresolved concerns past their official SLA deadline, distinguishing ordinary overdue cases from automatically escalated priorities.',
  showDepartment = false,
}) => {
  const [items, setItems] = useState([]);
  const [summary, setSummary] = useState({
    total_overdue: 0,
    automatically_escalated: 0,
    critical_sla_escalated: 0,
  });
  const [loading, setLoading] = useState(true);
  const [filters, setFilters] = useState({
    original_priority: '',
    effective_priority: '',
    status: '',
    min_overdue_hours: '',
    escalated_only: false,
  });

  const fetchOverdue = useCallback(
    async (active = filters) => {
      setLoading(true);
      try {
        const params = {};
        if (active.original_priority) params.original_priority = active.original_priority;
        if (active.effective_priority) params.effective_priority = active.effective_priority;
        if (active.status) params.status = active.status;
        if (active.min_overdue_hours) params.min_overdue_hours = active.min_overdue_hours;
        if (active.escalated_only) params.escalated_only = '1';

        const res = await api.get(endpoint, { params });
        setItems(res.data?.overdue_concerns || []);
        if (res.data?.summary) {
          setSummary(res.data.summary);
        }
      } catch (err) {
        console.error('Failed to load overdue concerns', err);
      } finally {
        setLoading(false);
      }
    },
    [endpoint, filters]
  );

  useEffect(() => {
    fetchOverdue(filters);
  }, [fetchOverdue, filters]);

  const handleFilterChange = (field, value) => {
    setFilters((prev) => ({ ...prev, [field]: value }));
  };

  return (
    <div className="card overflow-hidden border border-rose-200/80 shadow-sm">
      <div className="p-4 sm:p-5 bg-rose-50/60 border-b border-rose-200/70 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
        <div>
          <div className="flex items-center gap-2 flex-wrap">
            <AlertTriangle size={17} className="text-rose-600 shrink-0" />
            <h2 className="text-base font-bold text-slate-900">{title}</h2>
            <span className="px-2.5 py-0.5 rounded-full text-xs font-bold bg-rose-100 text-rose-800 border border-rose-200">
              {summary.total_overdue} Overdue
            </span>
            {summary.automatically_escalated > 0 && (
              <span className="px-2.5 py-0.5 rounded-full text-xs font-bold bg-orange-100 text-orange-800 border border-orange-200">
                {summary.automatically_escalated} Auto-Escalated
              </span>
            )}
            {summary.critical_sla_escalated > 0 && (
              <span className="px-2.5 py-0.5 rounded-full text-xs font-bold bg-red-600 text-white">
                {summary.critical_sla_escalated} CRITICAL – SLA ESCALATED
              </span>
            )}
          </div>
          <p className="text-xs text-slate-600 mt-1">{subtitle}</p>
        </div>

        <button
          type="button"
          onClick={() => fetchOverdue(filters)}
          disabled={loading}
          className="btn-secondary text-xs py-1.5 px-3 inline-flex items-center gap-1.5 self-start lg:self-center bg-white"
        >
          <RefreshCw size={13} className={loading ? 'animate-spin' : ''} />
          <span>Refresh</span>
        </button>
      </div>

      {/* Filters */}
      <div className="p-3.5 sm:p-4 bg-white border-b border-slate-200 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2.5 text-xs">
        <div>
          <label className="block text-[10px] font-bold text-slate-500 uppercase mb-1">
            <Filter size={10} className="inline mr-1" /> Original Priority
          </label>
          <select
            className="input-field py-1.5 text-xs bg-white"
            value={filters.original_priority}
            onChange={(e) => handleFilterChange('original_priority', e.target.value)}
          >
            <option value="">All Original</option>
            <option value="low">Low</option>
            <option value="medium">Medium</option>
            <option value="high">High</option>
            <option value="critical">Critical</option>
          </select>
        </div>

        <div>
          <label className="block text-[10px] font-bold text-slate-500 uppercase mb-1">
            Effective Priority
          </label>
          <select
            className="input-field py-1.5 text-xs bg-white"
            value={filters.effective_priority}
            onChange={(e) => handleFilterChange('effective_priority', e.target.value)}
          >
            <option value="">All Effective</option>
            <option value="low">Low</option>
            <option value="medium">Medium</option>
            <option value="high">High</option>
            <option value="critical">Critical</option>
          </select>
        </div>

        <div>
          <label className="block text-[10px] font-bold text-slate-500 uppercase mb-1">
            Status
          </label>
          <select
            className="input-field py-1.5 text-xs bg-white"
            value={filters.status}
            onChange={(e) => handleFilterChange('status', e.target.value)}
          >
            <option value="">All Unresolved</option>
            <option value="pending">Pending</option>
            <option value="in_progress">In Progress</option>
            <option value="escalated">Escalated</option>
            <option value="returned">Returned</option>
            <option value="approved">Approved</option>
          </select>
        </div>

        <div>
          <label className="block text-[10px] font-bold text-slate-500 uppercase mb-1">
            Min Overdue Duration
          </label>
          <select
            className="input-field py-1.5 text-xs bg-white"
            value={filters.min_overdue_hours}
            onChange={(e) => handleFilterChange('min_overdue_hours', e.target.value)}
          >
            <option value="">Any Overdue</option>
            <option value="12">12+ Hours Overdue</option>
            <option value="24">24+ Hours Overdue</option>
            <option value="48">48+ Hours Overdue</option>
          </select>
        </div>

        <div className="flex items-end">
          <label className="flex items-center gap-2 px-3 py-1.5 rounded-lg border border-slate-200 bg-slate-50 cursor-pointer w-full text-xs font-semibold text-slate-700">
            <input
              type="checkbox"
              checked={filters.escalated_only}
              onChange={(e) => handleFilterChange('escalated_only', e.target.checked)}
              className="rounded border-slate-300 text-rose-600 focus:ring-rose-500"
            />
            <span>Auto-Escalated Only</span>
          </label>
        </div>
      </div>

      {/* Table */}
      <div className="overflow-x-auto">
        <table className="w-full text-xs text-left">
          <thead className="text-[11px] uppercase text-slate-500 font-bold tracking-wider bg-slate-50 border-b border-slate-200">
            <tr>
              <th className="px-4 py-3">Concern</th>
              {showDepartment && <th className="px-4 py-3">Assigned Office</th>}
              <th className="px-4 py-3">Original Priority</th>
              <th className="px-4 py-3">Effective Priority</th>
              <th className="px-4 py-3">SLA Deadline &amp; Overdue</th>
              <th className="px-4 py-3">Escalation Status</th>
              <th className="px-4 py-3">Status</th>
              <th className="px-4 py-3 text-right">Action</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100 bg-white">
            {loading ? (
              <tr>
                <td colSpan={showDepartment ? 8 : 7} className="px-6 py-8 text-center text-slate-400">
                  Loading overdue concerns...
                </td>
              </tr>
            ) : items.length === 0 ? (
              <tr>
                <td colSpan={showDepartment ? 8 : 7} className="px-6 py-8 text-center text-slate-500">
                  <Clock size={22} className="mx-auto text-emerald-500 mb-1.5" />
                  <p className="font-semibold text-slate-700">No overdue concerns match the selected filters.</p>
                </td>
              </tr>
            ) : (
              items.map((item) => (
                <tr key={item.concern_id} className="hover:bg-rose-50/30 transition-colors">
                  <td className="px-4 py-3.5">
                    <div className="font-mono font-bold text-slate-500 text-[11px]">
                      #{item.concern_id}
                    </div>
                    <div className="font-bold text-slate-900 max-w-xs truncate" title={item.title}>
                      {item.title}
                    </div>
                  </td>
                  {showDepartment && (
                    <td className="px-4 py-3.5 text-slate-700 font-medium whitespace-nowrap">
                      {item.assigned_department || item.department_name || item.academic_unit_name || '—'}
                    </td>
                  )}
                  <td className="px-4 py-3.5 whitespace-nowrap">
                    <PriorityBadge priority={item.original_priority} size="xs" />
                  </td>
                  <td className="px-4 py-3.5 whitespace-nowrap">
                    <PriorityBadge
                      priority={item.effective_priority}
                      isOverridden={item.is_priority_overridden}
                      isSlaEscalated={item.is_sla_priority_escalated}
                      isCriticalSlaEscalated={item.is_critical_sla_escalated}
                      size="xs"
                    />
                  </td>
                  <td className="px-4 py-3.5 whitespace-nowrap">
                    <div className="font-bold text-rose-700">
                      {item.overdue_duration_label || `${item.overdue_hours}h`} overdue
                    </div>
                    <div className="text-[10px] text-slate-500">
                      Due: {item.sla_deadline_at ? new Date(item.sla_deadline_at).toLocaleString() : '—'}
                    </div>
                  </td>
                  <td className="px-4 py-3.5 max-w-xs">
                    {item.is_sla_priority_escalated ? (
                      <div className="space-y-0.5">
                        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-orange-100 text-orange-800 border border-orange-200">
                          Auto-Escalated ({item.escalation_stage?.replace(/_/g, ' ')})
                        </span>
                        {item.escalation_reason && (
                          <div className="text-[10px] text-slate-500 line-clamp-2">
                            {item.escalation_reason}
                          </div>
                        )}
                      </div>
                    ) : (
                      <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-slate-100 text-slate-600 border border-slate-200">
                        Overdue (Pending Threshold)
                      </span>
                    )}
                  </td>
                  <td className="px-4 py-3.5 whitespace-nowrap">
                    <StatusBadge status={item.status} size="xs" />
                  </td>
                  <td className="px-4 py-3.5 text-right whitespace-nowrap">
                    <Link
                      to={`${detailPrefix}/${item.concern_id}`}
                      className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg bg-[#1e3a8a] text-white font-bold text-[11px] hover:bg-blue-900 transition-colors"
                    >
                      <span>View Concern</span>
                      <ArrowUpRight size={12} />
                    </Link>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
    </div>
  );
};

export default OverdueConcernsSection;
