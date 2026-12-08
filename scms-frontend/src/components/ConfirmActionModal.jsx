import { useEffect, useId, useRef, useState } from 'react';
import {
  AlertCircle,
  AlertTriangle,
  ArrowRightLeft,
  ArrowUpRight,
  CheckCircle2,
  FileText,
  HelpCircle,
  Loader2,
  RotateCcw,
  Trash2,
  Unlink,
  XCircle,
} from 'lucide-react';

const ICON_MAP = {
  resolve: CheckCircle2,
  approve: CheckCircle2,
  return: RotateCcw,
  reject: AlertCircle,
  delete: Trash2,
  unlink: Unlink,
  escalate: ArrowUpRight,
  forward: ArrowUpRight,
  transfer: ArrowRightLeft,
  document: FileText,
  cancel: XCircle,
  warning: AlertTriangle,
  info: HelpCircle,
};

const VARIANT_CONFIG = {
  primary: {
    defaultIcon: HelpCircle,
    defaultEyebrow: 'Action Confirmation',
    iconBg: 'bg-blue-50 text-[#1e3a8a] border-blue-100',
    eyebrowBg: 'bg-slate-100 text-slate-700',
    confirmBtn: 'bg-blue-600 hover:bg-blue-700 text-white focus:ring-blue-500',
  },
  success: {
    defaultIcon: CheckCircle2,
    defaultEyebrow: 'Resolution & Approval',
    iconBg: 'bg-blue-50 text-[#1e3a8a] border-blue-100',
    eyebrowBg: 'bg-blue-50 text-[#1e3a8a]',
    confirmBtn: 'bg-blue-600 hover:bg-blue-700 text-white focus:ring-blue-500',
  },
  warning: {
    defaultIcon: AlertTriangle,
    defaultEyebrow: 'Review Action',
    iconBg: 'bg-amber-50 text-amber-700 border-amber-100',
    eyebrowBg: 'bg-amber-50 text-amber-800',
    confirmBtn: 'bg-amber-600 hover:bg-amber-700 text-white focus:ring-amber-500',
  },
  danger: {
    defaultIcon: AlertCircle,
    defaultEyebrow: 'Destructive Action',
    iconBg: 'bg-red-50 text-red-600 border-red-100',
    eyebrowBg: 'bg-red-50 text-red-700',
    confirmBtn: 'bg-red-600 hover:bg-red-700 text-white focus:ring-red-500',
  },
};

const ConfirmActionModal = ({
  isOpen,
  title,
  eyebrow = '',
  description,
  highlightText = '',
  confirmLabel = 'Confirm',
  cancelLabel = 'Cancel',
  variant = 'primary',
  iconType = '',
  loading = false,
  error = '',
  showInput = false,
  inputLabel = 'Notes (optional)',
  inputPlaceholder = '',
  defaultInputValue = '',
  inputRequired = false,
  onConfirm,
  onCancel,
}) => {
  const [inputValue, setInputValue] = useState(defaultInputValue);
  const dialogRef = useRef(null);
  const inputRef = useRef(null);
  const cancelBtnRef = useRef(null);
  const confirmBtnRef = useRef(null);
  const previousFocusRef = useRef(null);

  const titleId = useId();
  const descId = useId();
  const inputId = useId();

  useEffect(() => {
    if (!isOpen) return;
    setInputValue(defaultInputValue || '');
  }, [isOpen, defaultInputValue]);

  useEffect(() => {
    if (!isOpen) return;

    previousFocusRef.current = document.activeElement;

    const focusTimer = window.setTimeout(() => {
      if (showInput && inputRef.current) {
        inputRef.current.focus();
        inputRef.current.select();
      } else if (variant === 'danger' && cancelBtnRef.current) {
        cancelBtnRef.current.focus();
      } else if (confirmBtnRef.current) {
        confirmBtnRef.current.focus();
      }
    }, 0);

    const handleKeyDown = (e) => {
      if (e.key === 'Escape' && !loading) {
        e.preventDefault();
        onCancel?.();
        return;
      }

      if (e.key === 'Tab' && dialogRef.current) {
        const focusable = dialogRef.current.querySelectorAll(
          'button:not([disabled]), textarea:not([disabled]), input:not([disabled]), [tabindex]:not([tabindex="-1"])'
        );
        if (focusable.length === 0) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];

        if (e.shiftKey) {
          if (document.activeElement === first || !dialogRef.current.contains(document.activeElement)) {
            e.preventDefault();
            last.focus();
          }
        } else if (document.activeElement === last || !dialogRef.current.contains(document.activeElement)) {
          e.preventDefault();
          first.focus();
        }
      }
    };

    document.addEventListener('keydown', handleKeyDown);
    return () => {
      window.clearTimeout(focusTimer);
      document.removeEventListener('keydown', handleKeyDown);
      if (previousFocusRef.current && typeof previousFocusRef.current.focus === 'function') {
        previousFocusRef.current.focus();
      }
    };
  }, [isOpen, loading, onCancel, showInput, variant]);

  if (!isOpen) return null;

  const config = VARIANT_CONFIG[variant] || VARIANT_CONFIG.primary;
  const IconComponent = (iconType && ICON_MAP[iconType]) || config.defaultIcon;
  const resolvedEyebrow = eyebrow || config.defaultEyebrow;
  const confirmDisabled = loading || (showInput && inputRequired && !inputValue.trim());

  const handleSubmit = (e) => {
    e.preventDefault();
    if (confirmDisabled) return;
    onConfirm?.(showInput ? inputValue : undefined);
  };

  return (
    <div
      className="fixed inset-0 bg-slate-900/50 backdrop-blur-xs z-50 flex justify-center items-center p-4"
      onMouseDown={(e) => {
        if (e.target === e.currentTarget && !loading) {
          onCancel?.();
        }
      }}
    >
      <div
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        aria-describedby={description ? descId : undefined}
        className={`bg-white rounded-xl shadow-lg border border-slate-200 w-full ${
          showInput ? 'max-w-md' : 'max-w-sm'
        } overflow-hidden animate-in fade-in zoom-in-95 duration-150`}
      >
        <form onSubmit={handleSubmit}>
          <div className="p-6 sm:p-8 text-center flex flex-col items-center">
            <div className={`w-14 h-14 rounded-full flex items-center justify-center mb-4 shadow-2xs border ${config.iconBg}`}>
              <IconComponent size={26} aria-hidden="true" />
            </div>

            <span className={`inline-block px-2.5 py-0.5 rounded-full text-[11px] font-bold uppercase tracking-wider mb-2 ${config.eyebrowBg}`}>
              {resolvedEyebrow}
            </span>

            <h2 id={titleId} className="text-lg font-bold text-slate-900 mb-1.5 leading-snug break-words w-full">
              {title}
            </h2>

            {description && (
              <p
                id={descId}
                className={`text-xs sm:text-sm text-slate-600 leading-relaxed break-words w-full ${
                  showInput || error || highlightText ? 'mb-4' : 'mb-6'
                }`}
              >
                {description}
              </p>
            )}

            {highlightText && (
              <div className="font-bold text-[#1e3a8a] text-sm sm:text-base mb-5 break-words w-full">
                {highlightText}
              </div>
            )}

            {showInput && (
              <div className="w-full text-left mb-5">
                <label htmlFor={inputId} className="block text-xs font-semibold text-slate-700 mb-1.5">
                  {inputLabel}
                </label>
                <textarea
                  ref={inputRef}
                  id={inputId}
                  rows={3}
                  disabled={loading}
                  value={inputValue}
                  onChange={(e) => setInputValue(e.target.value)}
                  placeholder={inputPlaceholder}
                  className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs sm:text-sm text-slate-800 placeholder:text-slate-400 focus:border-[#1e3a8a] focus:outline-none focus:ring-2 focus:ring-blue-500/20 disabled:bg-slate-50 disabled:text-slate-500 break-words"
                />
              </div>
            )}

            {error && (
              <div className="w-full text-left mb-5 flex items-start gap-2 p-3 rounded-lg bg-red-50 border border-red-200 text-xs text-red-700 break-words">
                <AlertCircle size={15} className="shrink-0 mt-0.5 text-red-600" />
                <span>{error}</span>
              </div>
            )}

            <div className="flex gap-3 w-full">
              <button
                ref={cancelBtnRef}
                type="button"
                disabled={loading}
                onClick={onCancel}
                className="flex-1 py-2.5 px-4 bg-white border border-slate-200 text-slate-700 font-semibold text-xs sm:text-sm rounded-lg hover:bg-slate-50 transition-colors shadow-2xs disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
              >
                {cancelLabel}
              </button>
              <button
                ref={confirmBtnRef}
                type="submit"
                disabled={confirmDisabled}
                className={`flex-1 py-2.5 px-4 font-semibold text-xs sm:text-sm rounded-lg transition-colors shadow-2xs flex items-center justify-center gap-1.5 focus:outline-none focus:ring-2 focus:ring-offset-1 disabled:opacity-70 disabled:cursor-not-allowed cursor-pointer ${config.confirmBtn}`}
              >
                {loading ? (
                  <>
                    <Loader2 size={15} className="animate-spin" />
                    <span>Processing...</span>
                  </>
                ) : (
                  <span>{confirmLabel}</span>
                )}
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>
  );
};

export default ConfirmActionModal;
