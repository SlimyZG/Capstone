import { useState, useEffect, useMemo } from 'react';
import {
  Search,
  Upload,
  UserPlus,
  X,
  FolderOpen,
  AlertCircle,
  CheckCircle2,
  FileSpreadsheet,
  ShieldCheck,
  AlertTriangle,
} from 'lucide-react';
import api from '../api';
import PageHeader from '../components/PageHeader';
import EmptyState from '../components/EmptyState';
import PaginationControls from '../components/PaginationControls';

const CONFIGURED_ACADEMIC_TERMS = [
  '1st Semester, A.Y. 2025-2026',
  '2nd Semester, A.Y. 2025-2026',
  'Summer Term, A.Y. 2025-2026',
  '1st Semester, A.Y. 2026-2027',
  '2nd Semester, A.Y. 2026-2027',
  'Summer Term, A.Y. 2026-2027',
  '1st Semester, A.Y. 2027-2028',
  '2nd Semester, A.Y. 2027-2028',
  'Summer Term, A.Y. 2027-2028',
];

const DeanClassList = () => {
  const [students, setStudents] = useState([]);
  const [programs, setPrograms] = useState([]);
  const [loading, setLoading] = useState(true);
  const [searchTerm, setSearchTerm] = useState('');

  const [showAddModal, setShowAddModal] = useState(false);
  const [showUploadModal, setShowUploadModal] = useState(false);

  const [newStudent, setNewStudent] = useState({
    student_id_number: '',
    program_id: '',
    last_name: '',
    first_name: '',
    middle_initial: '',
    year_level: '',
    academic_term: '',
  });

  const [uploadFile, setUploadFile] = useState(null);
  const [academicTerm, setAcademicTerm] = useState('');
  const [confirmTerm, setConfirmTerm] = useState(false);
  const [previewData, setPreviewData] = useState(null);
  const [previewLoading, setPreviewLoading] = useState(false);
  const [actionLoading, setActionLoading] = useState(false);
  const [errorMsg, setErrorMsg] = useState('');
  const [successMsg, setSuccessMsg] = useState('');

  const [currentPage, setCurrentPage] = useState(1);
  const pageSize = 12;

  const fetchStudents = async () => {
    setLoading(true);
    try {
      const res = await api.get('/dean/class-list');
      setStudents(res.data.class_list || []);
      setPrograms(res.data.programs || []);
    } catch (err) {
      console.error(err);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchStudents();
  }, []);

  const resetUploadModal = () => {
    setUploadFile(null);
    setAcademicTerm('');
    setConfirmTerm(false);
    setPreviewData(null);
    setPreviewLoading(false);
    setActionLoading(false);
    setErrorMsg('');
  };

  const handleAddStudent = async (e) => {
    e.preventDefault();
    setErrorMsg('');
    setSuccessMsg('');
    setActionLoading(true);
    try {
      const payload = {
        student_id_number: newStudent.student_id_number.trim(),
        program_id: newStudent.program_id ? Number(newStudent.program_id) : undefined,
        last_name: newStudent.last_name.trim() || undefined,
        first_name: newStudent.first_name.trim() || undefined,
        middle_initial: newStudent.middle_initial.trim() || undefined,
        year_level: newStudent.year_level ? Number(newStudent.year_level) : undefined,
        academic_term: newStudent.academic_term.trim() || undefined,
      };
      await api.post('/dean/class-list', payload);
      setNewStudent({
        student_id_number: '',
        program_id: '',
        last_name: '',
        first_name: '',
        middle_initial: '',
        year_level: '',
        academic_term: '',
      });
      setShowAddModal(false);
      setSuccessMsg('Student added to the official class list.');
      fetchStudents();
    } catch (err) {
      setErrorMsg(
        err.response?.data?.message ||
          'Failed to add student. Ensure ID is 8 digits and not duplicate.'
      );
    } finally {
      setActionLoading(false);
    }
  };

  const handlePreviewFile = async () => {
    if (!uploadFile) return;
    setErrorMsg('');
    setPreviewLoading(true);

    const formData = new FormData();
    formData.append('file', uploadFile);
    if (academicTerm.trim()) {
      formData.append('academic_term', academicTerm.trim());
    }

    try {
      const res = await api.post('/dean/class-list/preview', formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });
      setPreviewData(res.data?.preview || null);
    } catch (err) {
      setPreviewData(null);
      setErrorMsg(
        err.response?.data?.message ||
          'Failed to preview class list file. Verify the file format (.xlsx, .csv, or .txt).'
      );
    } finally {
      setPreviewLoading(false);
    }
  };

  const handleUploadFile = async (e) => {
    e.preventDefault();
    if (!uploadFile) return;
    if (!academicTerm.trim() || !confirmTerm) {
      setErrorMsg(
        'Please specify the active Academic Term and confirm it before importing the roster.'
      );
      return;
    }

    setErrorMsg('');
    setSuccessMsg('');
    setActionLoading(true);

    const formData = new FormData();
    formData.append('file', uploadFile);
    formData.append('academic_term', academicTerm.trim());
    formData.append('confirm_term', confirmTerm ? '1' : '0');

    try {
      const res = await api.post('/dean/class-list/upload', formData, {
        headers: { 'Content-Type': 'multipart/form-data' },
      });
      resetUploadModal();
      setShowUploadModal(false);
      setSuccessMsg(res.data?.message || 'Class list uploaded successfully.');
      fetchStudents();
    } catch (err) {
      setErrorMsg(err.response?.data?.message || 'Failed to upload class list file.');
    } finally {
      setActionLoading(false);
    }
  };

  const getInitials = (name) => {
    if (!name || name === 'Pending Registration') return '?';
    return name
      .replace(/,/g, ' ')
      .split(/\s+/)
      .filter(Boolean)
      .map((n) => n[0])
      .join('')
      .toUpperCase()
      .slice(0, 2);
  };

  const filtered = useMemo(() => {
    const q = searchTerm.toLowerCase();
    return students.filter(
      (s) =>
        (s.student_id_number || '').toString().includes(searchTerm) ||
        (s.name || '').toLowerCase().includes(q) ||
        (s.formal_name || '').toLowerCase().includes(q) ||
        (s.course || '').toLowerCase().includes(q) ||
        (s.academic_term || '').toLowerCase().includes(q)
    );
  }, [students, searchTerm]);

  const totalPages = Math.ceil(filtered.length / pageSize);
  const paginated = useMemo(() => {
    const start = (currentPage - 1) * pageSize;
    return filtered.slice(start, start + pageSize);
  }, [filtered, currentPage, pageSize]);

  const headerActions = (
    <div className="flex items-center gap-2">
      <button
        onClick={() => {
          resetUploadModal();
          setShowUploadModal(true);
        }}
        className="btn-secondary text-xs py-2 px-3"
      >
        <Upload size={14} className="mr-1.5" /> Upload Roster (.xlsx / .csv)
      </button>
      <button
        onClick={() => {
          setErrorMsg('');
          setShowAddModal(true);
        }}
        className="btn-dark text-xs py-2 px-3.5"
      >
        <UserPlus size={14} className="mr-1.5" /> Add Student
      </button>
    </div>
  );

  return (
    <div className="space-y-6">
      <PageHeader
        category="Academic Affairs"
        title="College Class List"
        subtitle="Roster of authorized students enrolled in your academic unit with full names, course/year, academic term, and registration status."
        breadcrumbs={[{ label: 'Dashboard', path: '/dean' }, { label: 'Class List' }]}
        actions={headerActions}
      />

      {successMsg && (
        <div className="p-3.5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs flex items-center justify-between gap-2">
          <div className="flex items-center gap-2 font-semibold">
            <CheckCircle2 size={16} className="text-emerald-600 shrink-0" />
            <span>{successMsg}</span>
          </div>
          <button
            type="button"
            onClick={() => setSuccessMsg('')}
            className="text-emerald-600 hover:text-emerald-800"
          >
            <X size={14} />
          </button>
        </div>
      )}

      <div className="card overflow-hidden">
        {/* Search */}
        <div className="p-4 sm:p-5 border-b border-slate-200 flex flex-col sm:flex-row items-center justify-between gap-3 bg-slate-50/50">
          <div>
            <h2 className="text-base font-bold text-slate-900">
              Class List Students ({students.length})
            </h2>
            <p className="text-xs text-slate-500 mt-0.5">
              Filter by 8-digit Student ID, Student Name, Course, or Roster Academic Term
            </p>
          </div>
          <div className="relative w-full sm:w-80">
            <Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" />
            <input
              type="text"
              placeholder="Search ID, Name, Course, Term..."
              className="input-field pl-9"
              value={searchTerm}
              onChange={(e) => {
                setSearchTerm(e.target.value);
                setCurrentPage(1);
              }}
            />
          </div>
        </div>

        {/* Table */}
        <div className="overflow-x-auto">
          <table className="w-full text-sm text-left">
            <thead className="text-[11px] uppercase text-slate-500 font-bold tracking-wider bg-slate-50 border-b border-slate-200">
              <tr>
                <th className="px-5 py-3.5">Student ID</th>
                <th className="px-5 py-3.5">Full Student Name</th>
                <th className="px-5 py-3.5">Course &amp; Year</th>
                <th className="px-5 py-3.5">Roster Academic Term</th>
                <th className="px-5 py-3.5">Registration Status</th>
                <th className="px-5 py-3.5">Added to Class List</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {loading ? (
                <tr>
                  <td colSpan="6" className="px-6 py-12 text-center text-slate-400 text-sm">
                    Loading student roster...
                  </td>
                </tr>
              ) : filtered.length === 0 ? (
                <tr>
                  <td colSpan="6" className="p-0">
                    <EmptyState
                      icon={FolderOpen}
                      title="No students found"
                      description={
                        searchTerm
                          ? 'No students match your search criteria.'
                          : 'No students currently enrolled in the class list.'
                      }
                      className="border-0 shadow-none py-12"
                    />
                  </td>
                </tr>
              ) : (
                paginated.map((s) => {
                  const displayName = s.name || s.full_name || s.formal_name || 'Pending Registration';
                  return (
                    <tr key={s.id} className="hover:bg-slate-50/80 transition-colors">
                      <td className="px-5 py-4 font-mono font-bold text-xs text-slate-700 whitespace-nowrap">
                        {s.student_id_number}
                      </td>
                      <td className="px-5 py-4">
                        <div className="flex items-center gap-2.5">
                          <div className="h-7 w-7 rounded-full bg-blue-100 text-[#1e3a8a] flex items-center justify-center text-xs font-bold shrink-0">
                            {getInitials(displayName)}
                          </div>
                          <div>
                            <div className="font-semibold text-slate-900 text-xs">{displayName}</div>
                            {s.formal_name && s.formal_name !== displayName && (
                              <div className="text-[11px] text-slate-500">{s.formal_name}</div>
                            )}
                          </div>
                        </div>
                      </td>
                      <td className="px-5 py-4 text-xs text-slate-700 whitespace-nowrap">
                        {s.course || s.year_level ? (
                          <span className="inline-flex items-center gap-1.5 font-semibold text-slate-800">
                            {s.course && (
                              <span className="px-2 py-0.5 rounded-md bg-slate-100 text-slate-800 border border-slate-200">
                                {s.course}
                              </span>
                            )}
                            {s.year_level && (
                              <span className="text-slate-600">Year {s.year_level}</span>
                            )}
                          </span>
                        ) : (
                          <span className="text-slate-400">—</span>
                        )}
                      </td>
                      <td className="px-5 py-4 text-xs text-slate-600 whitespace-nowrap">
                        {s.academic_term || <span className="text-slate-400">—</span>}
                      </td>
                      <td className="px-5 py-4 whitespace-nowrap">
                        <span
                          className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold ${
                            s.is_registered
                              ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                              : 'bg-amber-50 text-amber-700 border border-amber-200'
                          }`}
                        >
                          {s.is_registered ? 'Registered Account' : 'Unregistered'}
                        </span>
                      </td>
                      <td className="px-5 py-4 text-xs text-slate-500 whitespace-nowrap">
                        {s.created_at ? new Date(s.created_at).toLocaleDateString() : '—'}
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>

        {/* Pagination */}
        <PaginationControls
          currentPage={currentPage}
          totalPages={totalPages}
          totalItems={filtered.length}
          pageSize={pageSize}
          onPageChange={setCurrentPage}
        />
      </div>

      {/* Add Student Modal */}
      {showAddModal && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4">
          <div className="bg-white rounded-xl shadow-lg border border-slate-200 max-w-md w-full p-6 animate-in fade-in zoom-in-95 duration-150">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
              <h3 className="text-base font-bold text-slate-900">Add Student to Roster</h3>
              <button
                onClick={() => setShowAddModal(false)}
                className="text-slate-400 hover:text-slate-600"
              >
                <X size={18} />
              </button>
            </div>

            {errorMsg && (
              <div className="p-3 bg-red-50 border border-red-200 text-red-700 text-xs rounded-lg mb-4 flex items-center gap-1.5">
                <AlertCircle size={14} className="shrink-0" />
                <span>{errorMsg}</span>
              </div>
            )}

            <form onSubmit={handleAddStudent} className="space-y-3.5">
              <div>
                <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                  Student ID Number (8 Digits) <span className="text-red-500">*</span>
                </label>
                <input
                  type="text"
                  maxLength={8}
                  placeholder="e.g. 20231234"
                  required
                  className="input-field font-mono"
                  value={newStudent.student_id_number}
                  onChange={(e) =>
                    setNewStudent((prev) => ({
                      ...prev,
                      student_id_number: e.target.value.replace(/\D/g, '').slice(0, 8),
                    }))
                  }
                />
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                <div>
                  <label className="block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1">
                    Last Name
                  </label>
                  <input
                    type="text"
                    placeholder="e.g. DELA CRUZ"
                    className="input-field text-xs"
                    value={newStudent.last_name}
                    onChange={(e) =>
                      setNewStudent((prev) => ({ ...prev, last_name: e.target.value }))
                    }
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1">
                    First Name
                  </label>
                  <input
                    type="text"
                    placeholder="e.g. JUAN"
                    className="input-field text-xs"
                    value={newStudent.first_name}
                    onChange={(e) =>
                      setNewStudent((prev) => ({ ...prev, first_name: e.target.value }))
                    }
                  />
                </div>
                <div>
                  <label className="block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1">
                    M.I.
                  </label>
                  <input
                    type="text"
                    maxLength={10}
                    placeholder="e.g. M"
                    className="input-field text-xs"
                    value={newStudent.middle_initial}
                    onChange={(e) =>
                      setNewStudent((prev) => ({ ...prev, middle_initial: e.target.value }))
                    }
                  />
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                <div>
                  <label className="block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1">
                    Program
                  </label>
                  <select
                    className="input-field text-xs"
                    value={newStudent.program_id}
                    onChange={(e) =>
                      setNewStudent((prev) => ({ ...prev, program_id: e.target.value }))
                    }
                  >
                    <option value="">
                      {programs.length > 0 ? 'Select Program' : 'No Configured Programs'}
                    </option>
                    {programs.map((p) => (
                      <option key={p.id} value={p.id}>
                        {p.code} — {p.name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label className="block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1">
                    Year Level
                  </label>
                  <select
                    className="input-field text-xs"
                    value={newStudent.year_level}
                    onChange={(e) =>
                      setNewStudent((prev) => ({ ...prev, year_level: e.target.value }))
                    }
                  >
                    <option value="">Select Year</option>
                    <option value="1">Year 1</option>
                    <option value="2">Year 2</option>
                    <option value="3">Year 3</option>
                    <option value="4">Year 4</option>
                    <option value="5">Year 5</option>
                  </select>
                </div>
              </div>

              <div>
                <label className="block text-[11px] font-bold text-slate-700 uppercase tracking-wider mb-1">
                  Academic Term Covered by This Class List
                </label>
                <select
                  className="input-field text-xs"
                  value={newStudent.academic_term}
                  onChange={(e) =>
                    setNewStudent((prev) => ({ ...prev, academic_term: e.target.value }))
                  }
                >
                  <option value="">Select Academic Term (Optional)</option>
                  {CONFIGURED_ACADEMIC_TERMS.map((term) => (
                    <option key={term} value={term}>
                      {term}
                    </option>
                  ))}
                </select>
              </div>

              <div className="flex justify-end gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => setShowAddModal(false)}
                  className="btn-secondary text-xs"
                >
                  Cancel
                </button>
                <button type="submit" disabled={actionLoading} className="btn-dark text-xs">
                  {actionLoading ? 'Adding...' : 'Add Student'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Upload Class List (.xlsx / .csv) Modal with Preview & Term Confirmation */}
      {showUploadModal && (
        <div className="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
          <div className="bg-white rounded-xl shadow-lg border border-slate-200 max-w-2xl w-full p-6 animate-in fade-in zoom-in-95 duration-150 my-8">
            <div className="flex items-center justify-between pb-3 border-b border-slate-100 mb-4">
              <div className="flex items-center gap-2">
                <FileSpreadsheet size={18} className="text-[#1e3a8a]" />
                <h3 className="text-base font-bold text-slate-900">
                  Upload &amp; Preview Class List Roster (.xlsx / .csv)
                </h3>
              </div>
              <button
                onClick={() => {
                  resetUploadModal();
                  setShowUploadModal(false);
                }}
                className="text-slate-400 hover:text-slate-600"
              >
                <X size={18} />
              </button>
            </div>

            {errorMsg && (
              <div className="p-3 bg-red-50 border border-red-200 text-red-700 text-xs rounded-lg mb-4 flex items-center gap-1.5">
                <AlertCircle size={14} className="shrink-0" />
                <span>{errorMsg}</span>
              </div>
            )}

            <form onSubmit={handleUploadFile} className="space-y-4">
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
                <div>
                  <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                    1. Select Roster Workbook / CSV <span className="text-red-500">*</span>
                  </label>
                  <input
                    type="file"
                    accept=".xlsx,.csv,.txt"
                    required
                    className="input-field text-xs py-2"
                    onChange={(e) => {
                      const file = e.target.files?.[0] || null;
                      setUploadFile(file);
                      setPreviewData(null);
                      setErrorMsg('');
                    }}
                  />
                  <p className="text-[11px] text-slate-500 mt-1">
                    Supports multi-column Excel (<code>.xlsx</code>) or CSV (<code>.csv</code>) with
                    Student ID, Last Name, First Name, Middle Initial, Course, and Year Level.
                  </p>
                </div>

                <div>
                  <label className="block text-xs font-bold text-slate-700 uppercase tracking-wider mb-1">
                    2. Academic Term Covered by This Class List <span className="text-red-500">*</span>
                  </label>
                  <select
                    required
                    className="input-field text-xs py-2"
                    value={academicTerm}
                    onChange={(e) => setAcademicTerm(e.target.value)}
                  >
                    <option value="" disabled>
                      Select Academic Term
                    </option>
                    {CONFIGURED_ACADEMIC_TERMS.map((term) => (
                      <option key={term} value={term}>
                        {term}
                      </option>
                    ))}
                  </select>
                  <p className="text-[11px] text-slate-500 mt-1">
                    Select the exact academic term covered by this class list before importing.
                  </p>
                </div>
              </div>

              <div className="flex items-center justify-between p-3 rounded-lg bg-slate-50 border border-slate-200">
                <div className="text-xs text-slate-600">
                  Run a read-only preview first to verify new records, existing matches, and any
                  invalid Student IDs excluded for manual review.
                </div>
                <button
                  type="button"
                  onClick={handlePreviewFile}
                  disabled={!uploadFile || previewLoading}
                  className="btn-secondary text-xs py-1.5 px-3 shrink-0 ml-3"
                >
                  {previewLoading ? 'Analyzing...' : 'Preview Roster'}
                </button>
              </div>

              {previewData && (
                <div className="space-y-3 p-4 rounded-xl bg-slate-50 border border-slate-200">
                  <div className="flex items-center justify-between">
                    <span className="text-xs font-bold text-slate-800 uppercase tracking-wider">
                      Roster Import Preview Summary
                    </span>
                    <span className="text-[11px] font-semibold text-slate-500">
                      Existing student accounts &amp; concerns are 100% preserved
                    </span>
                  </div>

                  <div className="grid grid-cols-2 sm:grid-cols-3 gap-2.5 text-xs">
                    <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                      <div className="text-[11px] text-slate-500">Valid New Roster Records</div>
                      <div className="text-base font-bold text-emerald-700">
                        {previewData.valid_new_count ?? 0}
                      </div>
                    </div>
                    <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                      <div className="text-[11px] text-slate-500">Existing Matching IDs</div>
                      <div className="text-base font-bold text-blue-700">
                        {previewData.existing_matching_count ?? 0}
                      </div>
                    </div>
                    <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                      <div className="text-[11px] text-slate-500">Records To Update Metadata</div>
                      <div className="text-base font-bold text-indigo-700">
                        {previewData.would_update_count ?? 0}
                      </div>
                    </div>
                    <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                      <div className="text-[11px] text-slate-500">Duplicates Skipped</div>
                      <div className="text-base font-bold text-slate-700">
                        {previewData.duplicate_count ?? 0}
                      </div>
                    </div>
                    <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                      <div className="text-[11px] text-slate-500">Invalid Rows Excluded</div>
                      <div className="text-base font-bold text-amber-700">
                        {previewData.invalid_count ?? 0}
                      </div>
                    </div>
                    <div className="p-2.5 rounded-lg bg-white border border-slate-200">
                      <div className="text-[11px] text-slate-500">Needs Manual Review</div>
                      <div className="text-base font-bold text-rose-700">
                        {previewData.needs_review_count ?? 0}
                      </div>
                    </div>
                  </div>

                  {Array.isArray(previewData.needs_review_records) &&
                    previewData.needs_review_records.length > 0 && (
                      <div className="p-3 rounded-lg bg-amber-50 border border-amber-200 text-amber-950 text-xs space-y-1.5">
                        <div className="flex items-center gap-1.5 font-bold text-amber-900">
                          <AlertTriangle size={14} className="text-amber-700 shrink-0" />
                          <span>
                            Excluded Records Requiring Manual Review (
                            {previewData.needs_review_records.length})
                          </span>
                        </div>
                        <div className="max-h-28 overflow-y-auto space-y-1 text-[11px]">
                          {previewData.needs_review_records.map((item, idx) => (
                            <div
                              key={`${item.student_id_number}-${idx}`}
                              className="flex items-center justify-between gap-2 bg-white/80 px-2.5 py-1 rounded border border-amber-200/70"
                            >
                              <span className="font-mono font-bold text-rose-700">
                                ID: {item.student_id_number || 'N/A'}
                              </span>
                              <span className="font-semibold text-slate-800 truncate">
                                {[item.last_name, item.first_name, item.middle_initial]
                                  .filter(Boolean)
                                  .join(', ') || 'Unknown Name'}
                              </span>
                              <span className="text-amber-800">
                                {item.review_issue || 'Invalid 8-digit Student ID'}
                              </span>
                            </div>
                          ))}
                        </div>
                      </div>
                    )}
                </div>
              )}

              {/* Mandatory Academic Term Confirmation */}
              <label className="flex items-start gap-2.5 p-3.5 rounded-xl bg-blue-50/70 border border-blue-200 text-xs text-slate-800 cursor-pointer">
                <input
                  type="checkbox"
                  checked={confirmTerm}
                  onChange={(e) => setConfirmTerm(e.target.checked)}
                  className="mt-0.5 rounded border-slate-300 text-[#1e3a8a] focus:ring-[#1e3a8a]"
                />
                <div className="leading-relaxed">
                  <div className="font-bold text-[#1e3a8a] flex items-center gap-1">
                    <ShieldCheck size={14} />
                    <span>Confirm Academic Term Covered by This Class List &amp; Safe Roster Import</span>
                  </div>
                  <p className="text-[11px] text-slate-600 mt-0.5">
                    I confirm that the uploaded class list covers the academic term{' '}
                    <strong>{academicTerm.trim() || '(select academic term above)'}</strong> for my
                    Academic Unit. Existing student accounts, concerns, and messages will be
                    preserved, and no user accounts will be auto-created.
                  </p>
                </div>
              </label>

              <div className="flex justify-end gap-2 pt-2">
                <button
                  type="button"
                  onClick={() => {
                    resetUploadModal();
                    setShowUploadModal(false);
                  }}
                  className="btn-secondary text-xs"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  disabled={
                    actionLoading ||
                    !uploadFile ||
                    !previewData ||
                    !academicTerm.trim() ||
                    !confirmTerm
                  }
                  className="btn-dark text-xs"
                >
                  {actionLoading ? 'Importing Roster...' : 'Confirm Term & Import Roster'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </div>
  );
};

export default DeanClassList;
