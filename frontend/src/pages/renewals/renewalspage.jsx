import { useEffect, useMemo, useRef, useState } from 'react';
import { Download, Eye, History, Pencil, RotateCcw, Trash2, Search, ChevronDown, Undo2, Users } from 'lucide-react';
import * as XLSX from 'xlsx';
import { jsPDF } from 'jspdf';
import autoTable from 'jspdf-autotable';
import { useLocation, useNavigate } from 'react-router-dom';
import api from '../../services/api';
import Modal from '../../components/Modal/Modal';
import Pagination from '../../components/Pagination/Pagination';
import SearchableDropdown from '../../components/SearchableDropdown/SearchableDropdown';
import { useConfirmation } from '../../components/Modal/useConfirmation';
import DateInput from '../../components/DateInput';
import SimStatusSummaryCards from '../../components/SimStatusSummaryCards/SimStatusSummaryCards';
import { showGlobalError } from '../../context/ErrorContext';
import { usePaymentModes } from '../../constants/paymentModes';
import { useAuth } from '../../context/AuthContext';
import { formatDate, formatDateTime } from '../../utils/date';
import { formatCustomerVehicleNo } from '../../utils/customerVehicle';
import WhatsAppButton from '../../components/WhatsAppButton/WhatsAppButton';
import './renewalspage.css';

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const STATUSES = ['Active', 'Renewed', 'Deactive', 'Expired', 'Safe Custody'];
const EMPTY_FILTERS = { search: '', customer_id: '', assigned_user_id: '', date_from: '', date_to: '', updated_date_from: '', updated_date_to: '', validity: '', status: '' };
const EMPTY_FORM = { action: '', action_date: '', reactivation_date: '', validity_months: '', payment_amount: '', amount_paid: '0', payment_status: 'Not Paid', payment_mode: '', payment_date: '', transaction_id: '', notes: '', expired_to_safe_days: '', safe_to_deactive_days: '', installation_date: '' };
const RENEWAL_ACTION_DRAFT_KEY = 'renewalPendingActionDraft';

const display = (value) => value === null || value === undefined || value === '' ? '-' : value;
const displayVehicleNo = formatCustomerVehicleNo;
const formatExportDate = (value) => value ? formatDate(value) : '';
const statusDateLabels = {
    Renewed: ['Renewed Date From', 'Renewed Date To'],
    Expired: ['Expired Date From', 'Expired Date To'],
    Deactive: ['Deactivation Date From', 'Deactivation Date To'],
    'Safe Custody': ['Safe Custody Date From', 'Safe Custody Date To'],
    Active: ['Renewal Date From', 'Renewal Date To']
};
const protectSpreadsheetValue = (value) => {
    if (typeof value !== 'string') return value ?? '';
    return /^[\t\r\n ]*[=+\-@]/.test(value) ? `'${value}` : value;
};
const formatValidity = (value) => `${value} ${Number(value) === 1 ? 'Month' : 'Months'}`;
const localDateToday = () => {
    const date = new Date();
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
};
const createPaymentEntry = () => ({
    request_key: `${Date.now()}-${Math.random()}`,
    transaction_type: 'shared_new',
    transaction_id: '',
    original_transaction_amount: '',
    amount: '',
    payment_mode: '',
    payment_date: localDateToday(),
    lookup: null,
    lookup_error: ''
});
const addCalendarMonths = (value, months) => {
    if (!value || !months) return '-';
    const [year, month, day] = String(value).slice(0, 10).split('-').map(Number);
    if (!year || !month || !day) return '-';
    const targetMonth = month - 1 + Number(months);
    const targetYear = year + Math.floor(targetMonth / 12);
    const normalizedMonth = (targetMonth % 12) + 1;
    const lastDay = new Date(Date.UTC(targetYear, normalizedMonth, 0)).getUTCDate();
    const normalizedDay = Math.min(day, lastDay);
    return `${targetYear}-${String(normalizedMonth).padStart(2, '0')}-${String(normalizedDay).padStart(2, '0')}`;
};
const Field = ({ label, children, className = '' }) => <label className={`form-group ${className}`.trim()}><span className="form-label">{label}</span>{children}</label>;
const ModalSection = ({ title, children }) => (
    <section style={{ marginBottom: 16, padding: 16, border: '1px solid #e2e8f0', borderRadius: 10, background: '#fff' }}>
        <h4 style={{ margin: '0 0 14px', paddingBottom: 9, borderBottom: '1px solid #e2e8f0', color: '#17243b', fontSize: 14, fontWeight: 700 }}>{title}</h4>
        {children}
    </section>
);
const ModalGrid = ({ children }) => (
    <div className="renewal-form-grid">
        {children}
    </div>
);
const InfoSection = ({ title, fields, record, inputStyle = false, onChange }) => <section style={{ marginBottom: 16, padding: 16, border: '1px solid #e2e8f0', borderRadius: 10, background: '#fff' }}><h4 style={{ margin: '0 0 14px', borderBottom: '1px solid #e2e8f0', paddingBottom: 9, color: '#17243b', fontSize: 14, fontWeight: 700 }}>{title}</h4><div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 12 }}>{fields.map(([label, key, isDate]) => { const rawValue = isDate ? formatDate(record?.[key]) : key === 'vehicle_no' ? displayVehicleNo(record) : key === 'validity_months' && record?.[key] ? formatValidity(record[key]) : display(record?.[key]); const inputValue = isDate ? String(record?.[key] || '').slice(0, 10) : String(record?.[key] ?? ''); const handleChange = (value) => onChange ? onChange(key, value) : (record[key] = value); return <div key={key}><strong>{label}</strong>{inputStyle ? isDate ? <DateInput className="form-control" value={inputValue} onChange={handleChange} allowFuture /> : <input className="form-control" type="text" defaultValue={inputValue} readOnly={false} onChange={(event) => handleChange(event.target.value)} /> : <div>{rawValue}</div>}</div>; })}</div></section>;

const RenewalsPage = () => {
    const PAYMENT_MODES = usePaymentModes();
    const { confirm, confirmationDialog } = useConfirmation();
    const location = useLocation();
    const navigate = useNavigate();
    const { hasPermission } = useAuth();
    const canAssignRenewals = hasPermission('customer_renewals.assign');
    const canTransferRenewals = hasPermission('customer_renewals.transfer');
    const canManageRenewalAssignments = canAssignRenewals || canTransferRenewals;
    const canRequestRenewalUndo = hasPermission('customer_renewals.undo_request');
    const canEditRenewal = hasPermission('customer_renewals.edit') || hasPermission('customer_renewals.renew');
    const canDeleteRenewal = hasPermission('renewals.delete');
    const exportMenuRef = useRef(null);
    const [rows, setRows] = useState([]);
    const [assignmentEmployees, setAssignmentEmployees] = useState([]);
    const [selectedRenewalIds, setSelectedRenewalIds] = useState(() => new Set());
    const [selectedRenewalRecords, setSelectedRenewalRecords] = useState({});
    const [selectedEmployeeId, setSelectedEmployeeId] = useState('');
    const [assigningRenewals, setAssigningRenewals] = useState(false);
    const [selectingAllRenewals, setSelectingAllRenewals] = useState(false);
    const [selectedAllFilteredKey, setSelectedAllFilteredKey] = useState('');
    const [assignmentSelectionMode, setAssignmentSelectionMode] = useState('unassigned');
    const [filters, setFilters] = useState(() => {
        const status = new URLSearchParams(location.search).get('status') || '';
        return STATUSES.includes(status) ? { ...EMPTY_FILTERS, status } : EMPTY_FILTERS;
    });
    const renewalFilterKeyRef = useRef(JSON.stringify({ filters, assignmentSelectionMode }));
    const [validities, setValidities] = useState([]);
    const [customers, setCustomers] = useState([]);
    const [summaryCounts, setSummaryCounts] = useState(null);
    const [summaryLoading, setSummaryLoading] = useState(true);
    const [summaryError, setSummaryError] = useState('');

    useEffect(() => {
        setAssignmentSelectionMode((current) => {
            if (current === 'unassigned' && !canAssignRenewals && canTransferRenewals) return 'assigned';
            if (current === 'assigned' && !canTransferRenewals && canAssignRenewals) return 'unassigned';
            return current;
        });
    }, [canAssignRenewals, canTransferRenewals]);
    const [years, setYears] = useState([]);
    const [pagination, setPagination] = useState({ page: 1, page_size: 10, total: 0 });
    const [loading, setLoading] = useState(true);
    const [modal, setModal] = useState(null);
    const [selected, setSelected] = useState(null);
    const [history, setHistory] = useState([]);
    const [historyPagination, setHistoryPagination] = useState({ page: 1, page_size: 10, total: 0 });
    const [historyLoading, setHistoryLoading] = useState(false);
    const [form, setForm] = useState(EMPTY_FORM);
    const [paymentEntries, setPaymentEntries] = useState([]);
    const [saving, setSaving] = useState(false);
    const [sendingWhatsappId, setSendingWhatsappId] = useState(null);
    const [exporting, setExporting] = useState(false);
    const [exportMenuOpen, setExportMenuOpen] = useState(false);
    const [exportNotice, setExportNotice] = useState('');
    const [notice, setNotice] = useState('');
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [undoTarget, setUndoTarget] = useState(null);
    const [undoReason, setUndoReason] = useState('');
    const [undoing, setUndoing] = useState(false);
    const [closeOldRenewalPayment, setCloseOldRenewalPayment] = useState(false);
    const [oldRenewalPayment, setOldRenewalPayment] = useState({
        amount_paid: '',
        payment_mode: '',
        payment_date: '',
        transaction_id: ''
    });
    const [oldRenewalTransactionError, setOldRenewalTransactionError] = useState('');
    const [requireRenewalSubmit, setRequireRenewalSubmit] = useState(false);
    const handledResubmissionRef = useRef('');
    const handledRenewalEditRef = useRef('');

    useEffect(() => {
        if (modal !== 'edit' || !selected) return;
        if (!requireRenewalSubmit && !form.action && !closeOldRenewalPayment) {
            sessionStorage.removeItem(RENEWAL_ACTION_DRAFT_KEY);
            return;
        }
        const draft = {
            renewalId: Number(selected.id || 0),
            form,
            paymentEntries: paymentEntries.map((entry) => ({
                ...entry,
                lookup: null,
                lookup_error: ''
            })),
            closeOldRenewalPayment,
            oldRenewalPayment,
            requireRenewalSubmit
        };
        if (draft.renewalId > 0) {
            sessionStorage.setItem(RENEWAL_ACTION_DRAFT_KEY, JSON.stringify(draft));
        }
    }, [modal, selected, form, paymentEntries, closeOldRenewalPayment, oldRenewalPayment, requireRenewalSubmit]);

    useEffect(() => {
        let active = true;
        const restoreDraft = async () => {
            if (!canEditRenewal) {
                sessionStorage.removeItem(RENEWAL_ACTION_DRAFT_KEY);
                return;
            }
            const rawDraft = sessionStorage.getItem(RENEWAL_ACTION_DRAFT_KEY);
            if (!rawDraft) return;
            let draft;
            try {
                draft = JSON.parse(rawDraft);
            } catch {
                sessionStorage.removeItem(RENEWAL_ACTION_DRAFT_KEY);
                return;
            }
            if (!draft?.renewalId) return;
            try {
                const response = await api.get(`/renewals/view.php?renewal_id=${Number(draft.renewalId)}`);
                if (!active) return;
                const renewal = response.data?.data?.renewal;
                if (!renewal) throw new Error('Renewal details were not returned.');
                setSelected(renewal);
                setForm({ ...EMPTY_FORM, ...(draft.form || {}) });
                setPaymentEntries(Array.isArray(draft.paymentEntries) && draft.paymentEntries.length
                    ? draft.paymentEntries.map((entry) => ({ ...createPaymentEntry(), ...entry }))
                    : [createPaymentEntry()]);
                setCloseOldRenewalPayment(Boolean(draft.closeOldRenewalPayment));
                setRequireRenewalSubmit(Boolean(draft.requireRenewalSubmit));
                setOldRenewalPayment({
                    amount_paid: '',
                    payment_mode: '',
                    payment_date: localDateToday(),
                    transaction_id: '',
                    ...(draft.oldRenewalPayment || {})
                });
                setModal('edit');
            } catch (error) {
                showGlobalError(error.response?.data?.message || error.message || 'Unable to restore the pending renewal action.');
            }
        };
        restoreDraft();
        return () => { active = false; };
    }, []);

    useEffect(() => {
        if (!canManageRenewalAssignments) return undefined;
        let active = true;
        const loadAssignmentEmployees = async () => {
            try {
                const response = await api.get('/renewals/assignment_employees.php');
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to load eligible employees.');
                }
                if (active) setAssignmentEmployees(response.data.data?.employees || []);
            } catch (error) {
                if (active) {
                    showGlobalError(error.response?.data?.message || error.message || 'Unable to load eligible employees.');
                }
            }
        };
        loadAssignmentEmployees();
        return () => { active = false; };
    }, [canManageRenewalAssignments]);

    const sendRenewalWhatsApp = async (renewalId) => {
    try {
        setSendingWhatsappId(renewalId);

        const response = await api.post(
            '/renewals/send_whatsapp.php',
            {
                renewal_id: renewalId
            }
        );

        if (response.data?.success) {
            alert('WhatsApp message sent successfully.');
        } else {
            throw new Error(
                response.data?.message ||
                'Failed to send WhatsApp message.'
            );
        }

    } catch (error) {
        console.error('Renewal WhatsApp error:', error);

        showGlobalError(
            error.response?.data?.message ||
            error.message ||
            'Failed to send WhatsApp message.'
        );

    } finally {
        setSendingWhatsappId(null);
    }
};

    const load = async (page = 1, nextFilters = filters, pageSize = pagination.page_size) => {
        try {
            setLoading(true);
            setSummaryLoading(true);
            setSummaryError('');
            const params = { page, page_size: pageSize, ...Object.fromEntries(Object.entries(nextFilters).filter(([, value]) => value !== '')) };
            const response = await api.get('/renewals/list.php', { params });
            const data = response.data?.data || {};
            const nextPagination = data.pagination || { page, page_size: pageSize, total: 0 };
            const totalPages = Math.max(
                1,
                Number(nextPagination.total_pages) || Math.ceil(Number(nextPagination.total || 0) / pageSize)
            );
            if (page > totalPages) {
                await load(totalPages, nextFilters, pageSize);
                return;
            }
            setRows(Array.isArray(data.renewals) ? data.renewals : []);
            setPagination(nextPagination);
            setValidities(Array.isArray(data.validities) ? data.validities : []);
            setYears(Array.isArray(data.years) ? data.years : []);
            setCustomers(Array.isArray(data.customers) ? data.customers : []);
            setSummaryCounts(data.summary_counts || null);
        } catch (error) {
            const message = error.response?.data?.message || error.message || 'Failed to load renewals.';
            setSummaryError(message);
            showGlobalError(message);
        } finally {
            setLoading(false);
            setSummaryLoading(false);
        }
    };

    const openRenewalResubmission = async (resubmission) => {
        if (!canEditRenewal) {
            showGlobalError('You do not have permission to perform renewal actions.');
            return;
        }
        try {
            setRequireRenewalSubmit(true);
            const response = await api.get(`/renewals/view.php?renewal_id=${Number(resubmission.renewalId)}`);
            const renewal = response.data?.data?.renewal;
            if (!renewal) throw new Error('Renewal details were not returned.');
            const payload = resubmission.payload || {};
            const action = String(payload.action_type || payload.action || '');

            if (resubmission.requestType === 'undo') {
                setUndoTarget({
                    ...renewal,
                    undo_history_id: Number(payload.history_id || 0)
                });
                setUndoReason(String(payload.reason || ''));
                return;
            }
            if (action === 'Delete Renewal') {
                setDeleteTarget(renewal);
                setModal('delete');
                return;
            }

            setSelected(renewal);
            if (action === 'Renewal Payment') {
                const previousPayment = payload.previous_pending_payment || {};
                setForm(EMPTY_FORM);
                setPaymentEntries([]);
                setCloseOldRenewalPayment(true);
                setOldRenewalPayment({
                    amount_paid: String(previousPayment.amount_paid || ''),
                    payment_mode: String(previousPayment.payment_mode || ''),
                    payment_date: String(previousPayment.payment_date || localDateToday()),
                    transaction_id: String(previousPayment.transaction_id || '')
                });
                setModal('edit');
                return;
            }

            setForm({
                ...EMPTY_FORM,
                action,
                action_date: String(payload.action_date || localDateToday()),
                reactivation_date: String(payload.reactivation_date || ''),
                validity_months: String(payload.validity_months || renewal.validity_months || ''),
                payment_amount: String(payload.payment_amount || ''),
                payment_mode: String(payload.payment_mode || ''),
                payment_date: String(payload.payment_date || localDateToday()),
                transaction_id: String(payload.transaction_id || ''),
                notes: String(payload.notes || payload.reason || ''),
                expired_to_safe_days: String(payload.expired_to_safe_days ?? renewal.expired_to_safe_days ?? ''),
                safe_to_deactive_days: String(payload.safe_to_deactive_days ?? renewal.safe_to_deactive_days ?? ''),
                installation_date: String(payload.installation_date || renewal.installation_date || '').slice(0, 10)
            });
            setCloseOldRenewalPayment(false);
            const savedEntries = Array.isArray(payload.payment_entries) ? payload.payment_entries : [];
            const entries = savedEntries.length
                ? savedEntries.map((entry) => ({
                    ...createPaymentEntry(),
                    ...entry,
                    amount: String(entry.amount ?? ''),
                    original_transaction_amount: String(entry.original_transaction_amount ?? ''),
                    payment_date: String(entry.payment_date || localDateToday()),
                    lookup: null,
                    lookup_error: ''
                }))
                : [createPaymentEntry()];
            for (const entry of entries) {
                if (entry.transaction_type !== 'shared_existing' || !/^[0-9]{6}$/.test(String(entry.transaction_id || ''))) continue;
                try {
                    const lookupResponse = await api.get('/renewals/lookup_transaction.php', {
                        params: {
                            transaction_id: entry.transaction_id,
                            customer_id: renewal.customer_id
                        }
                    });
                    entry.lookup = lookupResponse.data?.data || null;
                } catch (error) {
                    entry.lookup_error = error.response?.data?.message || error.message || 'Unable to look up this transaction.';
                }
            }
            setPaymentEntries(entries);
            setModal('edit');
        } catch (error) {
            showGlobalError(error.response?.data?.message || error.message || 'Unable to reopen the rejected renewal request.');
        }
    };

    useEffect(() => {
        const resubmission = location.state?.renewalVerificationResubmit;
        if (!resubmission) return;
        const key = String(resubmission.requestId || resubmission.renewalId || '');
        if (!key || handledResubmissionRef.current === key) return;
        handledResubmissionRef.current = key;
        navigate(`${location.pathname}${location.search}`, { replace: true, state: null });
        openRenewalResubmission(resubmission);
    }, [location.state, location.pathname, location.search, navigate]);

    useEffect(() => {
        const renewalEditId = Number(location.state?.renewalEditId || 0);
        if (!renewalEditId) return;
        if (handledRenewalEditRef.current === String(renewalEditId)) return;
        handledRenewalEditRef.current = String(renewalEditId);
        navigate(`${location.pathname}${location.search}`, { replace: true, state: null });
        openEdit({ id: renewalEditId }, {
            requireRenewalSubmit: location.state?.requireRenewalSubmit === true
        });
    }, [location.state, location.pathname, location.search, navigate]);

    useEffect(() => { load(1, filters); }, [filters.search, filters.customer_id, filters.assigned_user_id, filters.date_from, filters.date_to, filters.updated_date_from, filters.updated_date_to, filters.validity, filters.status]);

    useEffect(() => {
        if (!exportMenuOpen) return undefined;
        const closeMenu = (event) => {
            if (event.type === 'keydown' && event.key === 'Escape') {
                setExportMenuOpen(false);
            } else if (event.type === 'pointerdown' && !exportMenuRef.current?.contains(event.target)) {
                setExportMenuOpen(false);
            }
        };
        document.addEventListener('pointerdown', closeMenu);
        document.addEventListener('keydown', closeMenu);
        return () => {
            document.removeEventListener('pointerdown', closeMenu);
            document.removeEventListener('keydown', closeMenu);
        };
    }, [exportMenuOpen]);

    const localYears = useMemo(() => [...new Set([...years, ...rows.flatMap((row) => [row.installation_date, row.next_renewal_date]).filter(Boolean).map((date) => Number(String(date).slice(0, 4)))])].sort((a, b) => b - a), [years, rows]);
    const amountPaid = paymentEntries.reduce(
        (sum, entry) => sum + Math.round((Number(entry.amount) || 0) * 100),
        0
    ) / 100;
    const pending = Math.max(0, Number(form.payment_amount || 0) - amountPaid);
    const paymentStatus = amountPaid <= 0 ? 'Not Paid' : amountPaid < Number(form.payment_amount || 0) ? 'Partially Paid' : 'Paid';
    const oldRenewalPending = Math.max(0, Number(selected?.total_amount_pending || 0));
    const oldRenewalRemaining = Math.max(0, oldRenewalPending - Number(oldRenewalPayment.amount_paid || 0));
    const calculatedDate = useMemo(() => {
        if (!form.validity_months) return '-';
        const start = ['Renew SIM', 'Reactivate SIM'].includes(form.action)
            ? selected?.next_renewal_date
            : form.action === ''
                ? form.installation_date
                : '';
        return addCalendarMonths(start, Number(form.validity_months));
    }, [form.action, form.installation_date, form.validity_months, selected?.next_renewal_date]);

    const selectedRenewals = Object.values(selectedRenewalRecords)
        .filter((renewal) => selectedRenewalIds.has(Number(renewal.id)));
    const selectedAssignedCount = selectedRenewals.filter((renewal) => renewal.assigned_user_id !== null).length;
    const selectedUnassignedCount = selectedRenewals.length - selectedAssignedCount;
    const currentFilterKey = JSON.stringify({ filters, assignmentSelectionMode });
    const isTransferMode = assignmentSelectionMode === 'assigned';
    const allFilteredRenewalsSelected = pagination.total > 0 && (
        selectedAllFilteredKey === currentFilterKey ||
        selectedRenewalIds.size === pagination.total
    );
    const renewalTableColumnCount = 17 + (canManageRenewalAssignments ? 2 : 0);
    const assignmentEmployeeOptions = assignmentEmployees.map((employee) => ({
        value: String(employee.id),
        label: `${employee.employee_name} (${employee.role_name})`
    }));

    const toggleRenewalSelection = (renewal) => {
        const renewalId = Number(renewal.id);
        const isSelected = selectedRenewalIds.has(renewalId);
        setSelectedAllFilteredKey('');
        setSelectedRenewalIds((current) => {
            const updated = new Set(current);
            if (isSelected) updated.delete(renewalId);
            else updated.add(renewalId);
            return updated;
        });
        setSelectedRenewalRecords((current) => {
            const updated = { ...current };
            if (isSelected) delete updated[renewalId];
            else updated[renewalId] = renewal;
            return updated;
        });
    };

    const clearRenewalSelection = () => {
        setSelectedRenewalIds(new Set());
        setSelectedRenewalRecords({});
        setSelectedAllFilteredKey('');
    };

    const toggleFilteredRenewalSelection = async () => {
        if (allFilteredRenewalsSelected) {
            clearRenewalSelection();
            return;
        }
        const filterKey = currentFilterKey;
        setSelectingAllRenewals(true);
        try {
            const filterParams = Object.fromEntries(
                Object.entries(filters).filter(([, value]) => value !== '')
            );
            filterParams.assignment_status = assignmentSelectionMode;
            const response = await api.get('/renewals/assignment_ids.php', { params: filterParams });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to select filtered renewals.');
            }
            if (renewalFilterKeyRef.current !== filterKey) return;
            const records = response.data.data?.renewals || [];
            if (!records.length) {
                clearRenewalSelection();
                showGlobalError(isTransferMode
                    ? 'There are no assigned renewals matching the current filters.'
                    : 'There are no unassigned renewals matching the current filters.');
                return;
            }
            setSelectedRenewalIds(new Set(records.map((renewal) => Number(renewal.id))));
            setSelectedRenewalRecords(Object.fromEntries(
                records.map((renewal) => [Number(renewal.id), renewal])
            ));
            setSelectedAllFilteredKey(filterKey);
        } catch (error) {
            showGlobalError(error.response?.data?.message || error.message || 'Unable to select filtered renewals.');
        } finally {
            setSelectingAllRenewals(false);
        }
    };

    const assignSelectedRenewals = async () => {
        if (isTransferMode ? !canTransferRenewals : !canAssignRenewals) {
            showGlobalError('You do not have permission to perform this renewal assignment action.');
            return;
        }
        if (!selectedRenewalIds.size || !selectedEmployeeId) {
            showGlobalError('Select at least one renewal and an employee.');
            return;
        }
        const employee = assignmentEmployees.find((item) => String(item.id) === selectedEmployeeId);
        const confirmed = await confirm({
            title: isTransferMode ? 'Confirm Renewal Transfer' : 'Confirm Renewal Assignment',
            message: `${isTransferMode ? 'Transfer' : 'Assign'} ${selectedRenewalIds.size} selected renewal(s) to ${employee?.employee_name || 'the selected employee'}?`,
            confirmLabel: assigningRenewals ? 'Saving...' : isTransferMode ? 'Confirm Transfer' : 'Confirm Assignment',
            confirmClassName: 'btn-primary'
        });
        if (!confirmed) return;

        setAssigningRenewals(true);
        try {
            const response = await api.post(isTransferMode ? '/renewals/transfer.php' : '/renewals/assign.php', {
                renewal_ids: [...selectedRenewalIds],
                employee_id: Number(selectedEmployeeId)
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to assign selected renewals.');
            }
            const result = response.data.data || {};
            const summary = [];
            if (result.assigned) summary.push(`${result.assigned} assigned`);
            if (result.transferred) summary.push(`${result.transferred} transferred`);
            if (result.unchanged) summary.push(`${result.unchanged} already assigned to this employee`);
            setNotice(`${isTransferMode ? 'Transfer' : 'Assignment'} saved: ${summary.join(', ') || 'no changes'}.`);
            clearRenewalSelection();
            await load(pagination.page, filters);
        } catch (error) {
            showGlobalError(error.response?.data?.message || error.message || 'Unable to assign selected renewals.');
        } finally {
            setAssigningRenewals(false);
        }
    };

    const updateFilter = (key, value) => {
        clearRenewalSelection();
        const nextFilters = { ...filters, [key]: value };
        renewalFilterKeyRef.current = JSON.stringify({ filters: nextFilters, assignmentSelectionMode });
        setFilters(nextFilters);
    };
    const [dateFromLabel, dateToLabel] = statusDateLabels[filters.status] || statusDateLabels.Active;
    const resetRenewalFilters = () => {
        clearRenewalSelection();
        const clearedFilters = { ...EMPTY_FILTERS };
        renewalFilterKeyRef.current = JSON.stringify({ filters: clearedFilters, assignmentSelectionMode });
        setFilters(clearedFilters);
    };
    const updateAssignmentSelectionMode = (mode) => {
        clearRenewalSelection();
        renewalFilterKeyRef.current = JSON.stringify({ filters, assignmentSelectionMode: mode });
        setAssignmentSelectionMode(mode);
    };
    const updatePageSize = (nextPageSize) => {
        const totalPages = Math.max(1, Math.ceil(pagination.total / nextPageSize));
        load(Math.min(pagination.page, totalPages), filters, nextPageSize);
    };
    const exportRenewals = async (fileType) => {
        setExportMenuOpen(false);
        setExportNotice('');
        setExporting(true);
        try {
            const exportFilters = Object.fromEntries(
                Object.entries(filters).filter(([, value]) => value !== '')
            );
            const records = [];
            let page = 1;
            let totalPages = 1;

            do {
                const response = await api.get('/renewals/export.php', {
                    params: { ...exportFilters, page, page_size: 500 }
                });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to export renewal records.');
                }
                const data = response.data?.data || {};
                records.push(...(Array.isArray(data.renewals) ? data.renewals : []));
                totalPages = Math.max(1, Number(data.pagination?.total_pages) || 1);
                page += 1;
            } while (page <= totalPages);

            if (records.length === 0) {
                setExportNotice('No renewal records available to export.');
                return;
            }

            const headers = [
                'S.No',
                'Customer Name',
                'Mobile Number',
                'Vehicle Number',
                'Device Details / IMEI',
                'SIM Number',
                'SIM Number 2',
                'Installation Date',
                'Updated Date',
                'Renewal / Expiry Date',
                'Renewal Status',
                'Installation Person',
                'Dealer Name'
            ];
            const dataRows = records.map((record, index) => [
                index + 1,
                record.username || '',
                record.primary_mobile_no || '',
                displayVehicleNo(record),
                [
                    record.device_model ? `Device: ${record.device_model}` : '',
                    record.imei_no ? `IMEI: ${record.imei_no}` : ''
                ].filter(Boolean).join(' / '),
                record.sim_no_1 || '',
                record.sim_no_2 || '',
                formatExportDate(record.installation_date),
                formatExportDate(record.updated_date),
                formatExportDate(record.next_renewal_date),
                record.sim_status || '',
                record.installation_person || '',
                record.installation_person_type === 'Dealer' ? (record.installation_person || '') : ''
            ]);
            const fileDate = localDateToday().split('-').reverse().join('-');
            const fileName = `Eagletrazer_Renewals_${fileDate}`;

            if (fileType === 'xlsx') {
                const worksheet = XLSX.utils.aoa_to_sheet([
                    headers,
                    ...dataRows.map((row) => row.map(protectSpreadsheetValue))
                ]);
                worksheet['!cols'] = [8, 24, 16, 18, 30, 18, 18, 18, 18, 20, 18, 24, 24].map((wch) => ({ wch }));
                const workbook = XLSX.utils.book_new();
                XLSX.utils.book_append_sheet(workbook, worksheet, 'Renewals');
                XLSX.writeFile(workbook, `${fileName}.xlsx`, { bookType: 'xlsx' });
            } else {
                const doc = new jsPDF({ orientation: 'landscape', format: 'a3' });
                doc.setFontSize(14);
                doc.text('Eagletrazer Renewals', 14, 11);
                doc.setFontSize(8);
                doc.text(`Generated on: ${fileDate}`, 14, 16);
                autoTable(doc, {
                    head: [headers],
                    body: dataRows,
                    startY: 21,
                    showHead: 'everyPage',
                    styles: { fontSize: 7, cellPadding: 2, overflow: 'linebreak' },
                    headStyles: { fillColor: [37, 99, 235] },
                    margin: { left: 10, right: 10 },
                    didDrawPage: () => {
                        const pageNumber = doc.getNumberOfPages();
                        doc.setFontSize(8);
                        doc.text(`Page ${pageNumber}`, doc.internal.pageSize.getWidth() - 20, doc.internal.pageSize.getHeight() - 7);
                    }
                });
                doc.save(`${fileName}.pdf`);
            }

            setExportNotice(`Exported ${records.length} renewal records.`);
        } catch (error) {
            showGlobalError(error.response?.data?.message || error.message || 'Failed to export renewals.');
        } finally {
            setExporting(false);
        }
    };
    const openView = async (row) => {
        try { const response = await api.get(`/renewals/view.php?renewal_id=${row.id}`); setSelected(response.data?.data?.renewal || row); setModal('view'); }
        catch (error) { showGlobalError(error.response?.data?.message || 'Failed to load renewal details.'); }
    };
    const openEdit = async (row, options = {}) => {
        if (!canEditRenewal) {
            showGlobalError('You do not have permission to perform renewal actions.');
            return;
        }
        try {
            setRequireRenewalSubmit(options.requireRenewalSubmit === true);
            const response = await api.get(`/renewals/view.php?renewal_id=${row.id}`);
            const renewal = response.data?.data?.renewal || row;
            setSelected(renewal);
            setForm({ ...EMPTY_FORM, action_date: localDateToday(), payment_date: localDateToday(), validity_months: renewal.validity_months || '', action: '', expired_to_safe_days: renewal.expired_to_safe_days ?? '', safe_to_deactive_days: renewal.safe_to_deactive_days ?? '', installation_date: String(renewal.installation_date || '').slice(0, 10) });
            setPaymentEntries([createPaymentEntry()]);
            setCloseOldRenewalPayment(false);
            setOldRenewalPayment({ amount_paid: '', payment_mode: '', payment_date: localDateToday(), transaction_id: '' });
            setModal('edit');
        } catch (error) { showGlobalError(error.response?.data?.message || 'Failed to load renewal for editing.'); }
    };
    const openHistory = () => {
        setHistoryPagination((current) => ({ ...current, page: 1 }));
        setModal('history');
    };

    useEffect(() => {
        if (modal !== 'history' || !selected?.id) return undefined;
        let active = true;
        const loadHistory = async () => {
            setHistoryLoading(true);
            try {
                const response = await api.get('/renewals/history.php', {
                    params: {
                        renewal_id: selected.id,
                        page: historyPagination.page,
                        page_size: historyPagination.page_size
                    }
                });
                if (!active) return;
                setHistory(response.data?.data?.history || []);
                setHistoryPagination((current) => ({
                    ...current,
                    ...(response.data?.data?.pagination || {})
                }));
            } catch (error) {
                if (active) showGlobalError(error.response?.data?.message || 'Failed to load renewal history.');
            } finally {
                if (active) setHistoryLoading(false);
            }
        };
        loadHistory();
        return () => {
            active = false;
        };
    }, [modal, selected?.id, historyPagination.page, historyPagination.page_size]);
    const undoRenewal = async () => {
        if (!undoTarget || !undoReason.trim() || undoing) return;
        try {
            setUndoing(true);
            const response = await api.post('/renewals/undo.php', {
                renewal_id: Number(undoTarget.id),
                history_id: Number(undoTarget.undo_history_id),
                reason: undoReason.trim()
            });
            setNotice(response.data?.message || 'Renewal undo submitted for verification.');
            setUndoTarget(null);
            setUndoReason('');
            await load(pagination.page, filters);
        } catch (error) {
            showGlobalError(error.response?.data?.message || error.message || 'Unable to undo this renewal.');
        } finally {
            setUndoing(false);
        }
    };
    const executeAction = async () => {
        if (!selected) return;
        if (form.expired_to_safe_days !== '' && (Number(form.expired_to_safe_days) < 0 || !Number.isInteger(Number(form.expired_to_safe_days)))) {
            showGlobalError('Expired → Safe Custody Days must be a non-negative integer.');
            return;
        }
        if (form.safe_to_deactive_days !== '' && (Number(form.safe_to_deactive_days) < 0 || !Number.isInteger(Number(form.safe_to_deactive_days)))) {
            showGlobalError('Safe Custody → Deactive Days must be a non-negative integer.');
            return;
        }
        if (form.action === 'Safe Custody' && !form.action_date) {
            showGlobalError('Please select a Safe Custody Date.');
            return;
        }
        if (form.action === 'Deactivate SIM' || form.action === 'Safe Custody') { setModal('confirm'); return; }
        await saveAction();
    };
    const closeActionModal = () => {
        if (requireRenewalSubmit) return;
        if (saving) return;
        sessionStorage.removeItem(RENEWAL_ACTION_DRAFT_KEY);
        setModal(null);
        setRequireRenewalSubmit(false);
        setForm(EMPTY_FORM);
        setPaymentEntries([]);
        setCloseOldRenewalPayment(false);
        setOldRenewalPayment({ amount_paid: '', payment_mode: '', payment_date: '', transaction_id: '' });
        setOldRenewalTransactionError('');
    };
    const updatePaymentEntry = (index, key, value) => {
        setPaymentEntries((current) => current.map((entry, entryIndex) => {
            if (entryIndex !== index) return entry;
            const updated = { ...entry, [key]: value };
            if (key === 'transaction_id' || key === 'transaction_type') {
                updated.lookup = null;
                updated.lookup_error = '';
            }
            if (key === 'transaction_type' && value === 'none') {
                updated.transaction_id = '';
                updated.payment_mode = 'Cash';
            }
            if (key === 'transaction_type' && ['shared_new', 'shared_existing'].includes(value) && updated.payment_mode === 'Cash') {
                updated.payment_mode = '';
            }
            return updated;
        }));
    };
    const addPaymentEntry = () => setPaymentEntries((current) => [...current, createPaymentEntry()]);
    const removePaymentEntry = (index) => setPaymentEntries((current) => current.filter((_, entryIndex) => entryIndex !== index));
    const lookupSharedRenewalTransaction = async (index) => {
        const entry = paymentEntries[index];
        const transactionId = String(entry?.transaction_id || '');
        if (!/^[0-9]{6}$/.test(transactionId)) return;
        try {
            if (entry?.transaction_type === 'shared_new') {
                const response = await api.get('/renewals/check_transaction_id.php', {
                    params: { transaction_id: transactionId }
                });
                const available = response.data?.data?.available !== false;
                setPaymentEntries((current) => current.map((item, entryIndex) => (
                    entryIndex === index
                        ? {
                            ...item,
                            lookup: null,
                            lookup_error: available
                                ? ''
                                : response.data?.message || 'This transaction ID already exists. Select Existing Transaction to allocate its remaining balance.'
                        }
                        : item
                )));
                return;
            }
            if (entry?.transaction_type !== 'shared_existing') return;
            const response = await api.get('/renewals/lookup_transaction.php', {
                params: {
                    transaction_id: transactionId,
                    customer_id: selected?.customer_id
                }
            });
            const lookup = response.data?.data || {};
            setPaymentEntries((current) => current.map((item, entryIndex) => (
                entryIndex === index
                    ? { ...item, lookup, lookup_error: '', payment_mode: lookup.payment_mode || item.payment_mode }
                    : item
            )));
        } catch (error) {
            setPaymentEntries((current) => current.map((item, entryIndex) => (
                entryIndex === index
                    ? { ...item, lookup: null, lookup_error: error.response?.data?.message || error.message || 'Unable to look up this transaction.' }
                    : item
            )));
        }
    };
    const checkOldRenewalTransaction = async () => {
        const transactionId = String(oldRenewalPayment.transaction_id || '');
        if (!/^[0-9]{6}$/.test(transactionId)) {
            setOldRenewalTransactionError(transactionId ? 'Transaction ID must contain exactly 6 digits.' : '');
            return;
        }
        try {
            const response = await api.get('/renewals/check_transaction_id.php', {
                params: { transaction_id: transactionId }
            });
            setOldRenewalTransactionError(
                response.data?.data?.available === false ? 'Transaction ID is already in use.' : ''
            );
        } catch (error) {
            setOldRenewalTransactionError(error.response?.data?.message || 'Unable to verify this Transaction ID.');
        }
    };
    const updateDetail = (key, value) => setSelected((current) => ({ ...current, [key]: value }));
    const saveAction = async () => {
        if (['Renew SIM', 'Reactivate SIM'].includes(form.action) && !selected?.next_renewal_date) {
            showGlobalError('The saved Next Renewal Date is missing. Renewal cannot be completed.');
            return;
        }
        if (['Renew SIM', 'Reactivate SIM'].includes(form.action) && !form.validity_months) {
            showGlobalError('Please select a Validity.');
            return;
        }
        if (['Renew SIM', 'Safe Custody'].includes(form.action) && !form.action_date) {
            showGlobalError('Please select the actual action date.');
            return;
        }
        if (form.action === 'Reactivate SIM' && !form.reactivation_date) {
            showGlobalError('Please select an Actual Reactivation Date.');
            return;
        }
        if (['Renew SIM', 'Reactivate SIM'].includes(form.action)) {
            if (!Number.isFinite(Number(form.payment_amount)) || Number(form.payment_amount) <= 0) {
                showGlobalError(`Please enter a ${form.action === 'Renew SIM' ? 'Renewal' : 'Reactivation'} Total Amount greater than zero.`);
                return;
            }
            const invalidAmountEntry = paymentEntries.find((entry) => (
                entry.amount !== '' && (
                    !Number.isFinite(Number(entry.amount)) ||
                    Number(entry.amount) < 0 ||
                    Math.abs(Number(entry.amount) * 100 - Math.round(Number(entry.amount) * 100)) > 0.00001
                )
            ));
            if (invalidAmountEntry) {
                showGlobalError('Payment entry amounts must be valid non-negative amounts with at most two decimal places.');
                return;
            }
            if (amountPaid > Number(form.payment_amount || 0)) {
                showGlobalError('Amount Paid cannot exceed Total Amount.');
                return;
            }
            for (const [index, entry] of paymentEntries.entries()) {
                const entryAmount = Number(entry.amount || 0);
                const transactionId = String(entry.transaction_id || '').trim();
                if (entryAmount <= 0) {
                    if (transactionId) {
                        showGlobalError(`Enter an amount for payment entry ${index + 1}.`);
                        return;
                    }
                    continue;
                }
                if (!entry.payment_mode) {
                    showGlobalError(`Select a Payment Mode for payment entry ${index + 1}.`);
                    return;
                }
                if (!entry.payment_date) {
                    showGlobalError(`Select a Payment Date for payment entry ${index + 1}.`);
                    return;
                }
                if (entry.payment_mode !== 'Cash' && !/^[0-9]{6}$/.test(transactionId)) {
                    showGlobalError(`Payment entry ${index + 1} needs a 6-digit transaction ID.`);
                    return;
                }
                if (transactionId && !/^[0-9]{6}$/.test(transactionId)) {
                    showGlobalError(`Payment entry ${index + 1} needs a 6-digit transaction ID.`);
                    return;
                }
                if (entry.transaction_type === 'shared_new') {
                    const originalAmount = Number(entry.original_transaction_amount);
                    if (!Number.isFinite(originalAmount) || originalAmount <= 0) {
                        showGlobalError(`Enter the original transaction amount for payment entry ${index + 1}.`);
                        return;
                    }
                    if (entryAmount > originalAmount) {
                        showGlobalError(`Payment entry ${index + 1} cannot exceed the original transaction amount.`);
                        return;
                    }
                    if (entry.lookup_error) {
                        showGlobalError(entry.lookup_error);
                        return;
                    }
                }
                if (entry.transaction_type === 'shared_existing') {
                    if (entry.lookup_error) {
                        showGlobalError(entry.lookup_error);
                        return;
                    }
                    if (!entry.lookup) {
                        showGlobalError(`Look up the shared transaction for payment entry ${index + 1}.`);
                        return;
                    }
                    if (entry.payment_mode !== entry.lookup.payment_mode) {
                        showGlobalError(`Payment entry ${index + 1} must use the shared transaction's payment mode.`);
                        return;
                    }
                    if (entryAmount > Number(entry.lookup.available_balance || 0)) {
                        showGlobalError(`Payment entry ${index + 1} exceeds the available transaction balance.`);
                        return;
                    }
                }
                if (entry.transaction_type === 'none' && (entry.payment_mode !== 'Cash' || transactionId)) {
                    showGlobalError('No Transaction ID can only be used for cash payments.');
                    return;
                }
            }
        }
        try {
            setSaving(true);
            const savedPaymentEntries = paymentEntries
                .filter((entry) => Number(entry.amount || 0) > 0)
                .map((entry) => ({
                    transaction_type: entry.transaction_type,
                    transaction_id: entry.transaction_id,
                    original_transaction_amount: entry.original_transaction_amount,
                    amount: Number(entry.amount),
                    payment_mode: entry.payment_mode,
                    payment_date: entry.payment_date
                }));
            const reviewPaymentEntries = paymentEntries
                .filter((entry) => Number(entry.amount || 0) > 0)
                .map((entry) => {
                    const allocatedAmount = Number(entry.amount);
                    const originalAmount = Number(
                        entry.lookup?.original_amount || entry.original_transaction_amount || 0
                    );
                    const isSharedTransaction = ['shared_new', 'shared_existing'].includes(entry.transaction_type);
                    const availableBefore = entry.transaction_type === 'shared_existing'
                        ? Number(entry.lookup?.available_balance || 0)
                        : originalAmount;
                    return {
                        transaction_type: entry.transaction_type,
                        transaction_id: entry.transaction_id,
                        original_transaction_amount: originalAmount || null,
                        allocated_amount: allocatedAmount,
                        payment_mode: entry.payment_mode,
                        payment_date: entry.payment_date,
                        ...(isSharedTransaction ? {
                            already_allocated: Number(entry.lookup?.already_allocated || 0),
                            available_balance_now: availableBefore,
                            remaining_balance_after: Math.max(0, availableBefore - allocatedAmount)
                        } : {})
                    };
                });
            const response = await api.post('/renewals/action.php', {
                ...form,
                action_type: form.action,
                renewal_id: selected.id,
                payment_amount: Number(form.payment_amount || 0),
                amount_paid: amountPaid,
                payment_status: paymentStatus,
                payment_entries: savedPaymentEntries,
                review_payment_entries: reviewPaymentEntries,
                expired_to_safe_days: Number(form.expired_to_safe_days),
                safe_to_deactive_days: Number(form.safe_to_deactive_days),
                installation_date: form.installation_date
            });
            setNotice(response.data?.message || 'Renewal action submitted for Super Admin verification.');
            sessionStorage.removeItem(RENEWAL_ACTION_DRAFT_KEY);
            setRequireRenewalSubmit(false);
            setModal(null);
            setForm(EMPTY_FORM);
            setPaymentEntries([]);
            await load(pagination.page, filters);
        } catch (error) { showGlobalError(error.response?.data?.message || error.message || 'Renewal action failed.'); }
        finally { setSaving(false); }
    };
    const recordOldRenewalPayment = async () => {
        if (!selected) return;
        if (oldRenewalTransactionError) {
            showGlobalError(oldRenewalTransactionError);
            return;
        }
        const outstanding = Number(selected.total_amount_pending || 0);
        const amount = Number(oldRenewalPayment.amount_paid);
        if (!Number.isFinite(amount) || amount <= 0) {
            showGlobalError('Enter an old renewal payment greater than zero.');
            return;
        }
        if (amount > outstanding) {
            showGlobalError(`Old renewal payment cannot exceed the outstanding balance of ₹${outstanding.toFixed(2)}.`);
            return;
        }
        if (!oldRenewalPayment.payment_mode) {
            showGlobalError('Please select a Payment Mode for the old renewal payment.');
            return;
        }
        if (!oldRenewalPayment.payment_date) {
            showGlobalError('Please select a Payment Date for the old renewal payment.');
            return;
        }
        if (oldRenewalPayment.payment_mode !== 'Cash' && !/^[0-9]{6}$/.test(oldRenewalPayment.transaction_id)) {
            showGlobalError('The old renewal Transaction ID must contain exactly 6 digits.');
            return;
        }
        try {
            setSaving(true);
            const response = await api.post('/renewals/action.php', {
                renewal_id: selected.id,
                action_type: 'Renewal Payment',
                previous_pending_payment: oldRenewalPayment
            });
            setNotice(response.data?.message || 'Old renewal payment submitted for Super Admin verification.');
            sessionStorage.removeItem(RENEWAL_ACTION_DRAFT_KEY);
            setCloseOldRenewalPayment(false);
            setOldRenewalPayment({ amount_paid: '', payment_mode: '', payment_date: localDateToday(), transaction_id: '' });
            try {
                const response = await api.get(`/renewals/view.php?renewal_id=${selected.id}`);
                const updatedRenewal = response.data?.data?.renewal;
                if (!updatedRenewal) throw new Error('Renewal details were not returned.');
                setSelected(updatedRenewal);
            } catch (refreshError) {
                showGlobalError(`Old payment was saved, but renewal details could not be refreshed: ${refreshError.response?.data?.message || refreshError.message}`);
            }
            await load(pagination.page, filters);
        } catch (error) {
            showGlobalError(error.response?.data?.message || error.message || 'Failed to record old renewal payment.');
        } finally {
            setSaving(false);
        }
    };
    const deleteRenewal = async () => {
        try {
            setSaving(true);
            const response = await api.delete(`/renewals/delete.php?id=${deleteTarget.id}`);
            setNotice(response.data?.message || 'Renewal deletion submitted for Super Admin verification.');
            setDeleteTarget(null);
            setModal(null);
            await load(Math.min(pagination.page, Math.max(1, Math.ceil((pagination.total - 1) / pagination.page_size))), filters);
        } catch (error) { showGlobalError(error.response?.data?.message || error.message || 'Failed to delete renewal.'); }
        finally { setSaving(false); }
    };
    const normalizedStatus = String(selected?.sim_status || '').trim().toLowerCase().replace(/[\s_-]/g, '');
    const availableActions = ['deactive', 'deactivated'].includes(normalizedStatus)
        ? ['Renew SIM', 'Reactivate SIM']
        : normalizedStatus === 'safecustody'
            ? ['Renew SIM', 'Deactivate SIM']
            : ['active', 'renewed', 'expired'].includes(normalizedStatus)
                ? ['Renew SIM', 'Deactivate SIM', 'Safe Custody']
                : [];
    const renewalDetailFields = [
        ['Next Renewal Date', 'next_renewal_date', true],
        ['Validity', 'validity_months'],
        ['SIM Status', 'sim_status'],
        ...(selected?.safe_custody_date ? [['Safe Custody Date', 'safe_custody_date', true]] : []),
        ...(selected?.reactivation_date ? [['Reactivation Date', 'reactivation_date', true]] : []),
        ...(selected?.last_renewed_date ? [['Last Renewed Date', 'last_renewed_date', true]] : [])
    ];

    return <div className="page-container"><div className="card">
        <div className="page-header"><div><h2>Renewals</h2><p className="page-subtitle">Review upcoming SIM renewals and manage lifecycle actions.</p></div><div className="renewals-toolbar-actions">
            <div className="renewals-export" ref={exportMenuRef}>
                <button
                    className="btn btn-outline renewals-export-toggle"
                    type="button"
                    aria-haspopup="menu"
                    aria-expanded={exportMenuOpen}
                    onClick={() => setExportMenuOpen((open) => !open)}
                    disabled={exporting}
                >
                    <Download size={16} /> {exporting ? 'Exporting...' : 'Export'} <ChevronDown size={15} />
                </button>
                {exportMenuOpen && <div className="renewals-export-menu" role="menu">
                    <button type="button" role="menuitem" onClick={() => exportRenewals('xlsx')} disabled={exporting}>Export to Excel (.xlsx)</button>
                    <button type="button" role="menuitem" onClick={() => exportRenewals('pdf')} disabled={exporting}>Export to PDF (.pdf)</button>
                </div>}
            </div>
            <button className="btn" type="button" onClick={() => load(pagination.page, filters)}><RotateCcw size={16} /> Refresh</button>
        </div></div>
        {notice && <div className="alert alert-success" role="status">{notice}</div>}
        <SimStatusSummaryCards
            counts={summaryCounts}
            loading={summaryLoading}
            error={summaryError}
            selectedStatus={filters.status}
            onSelectStatus={(status) => updateFilter('status', status)}
        />
        {exportNotice && <div className={`renewals-export-notice${exportNotice.startsWith('No renewal') ? ' is-empty' : ''}`} role="status">{exportNotice}</div>}
        <div className="table-filter-card card" style={{ padding: '20px 22px', marginBottom: '20px' }}>
            <div className="table-filter-grid">
                
                {/* SEARCH */}
                <div className="filter-group">
                    <label className="filter-label">Search</label>
                    <div className="search-input-wrapper">
                        <Search size={16} className="search-icon" />
                        <input className="form-control filter-input has-icon table-filter-search" placeholder="Search username, mobile, vehicle, IMEI, SIM, model" value={filters.search} onChange={(event) => updateFilter('search', event.target.value)} />
                    </div>
                </div>

                <div className="filter-group">
                    <label className="filter-label" htmlFor="renewals-customer-filter">Customer</label>
                    <select
                        id="renewals-customer-filter"
                        className="form-control filter-input"
                        value={filters.customer_id}
                        onChange={(event) => updateFilter('customer_id', event.target.value)}
                    >
                        <option value="">All Customers</option>
                        {customers.map((customer) => (
                            <option key={customer.id} value={customer.id}>
                                {customer.username}{customer.primary_mobile_no ? ` (${customer.primary_mobile_no})` : ''}
                            </option>
                        ))}
                    </select>
                </div>

                {canManageRenewalAssignments && (
                    <div className="filter-group">
                        <label className="filter-label" htmlFor="renewals-assigned-user-filter">Assigned User</label>
                        <select
                            id="renewals-assigned-user-filter"
                            className="form-control filter-input"
                            value={filters.assigned_user_id}
                            onChange={(event) => updateFilter('assigned_user_id', event.target.value)}
                        >
                            <option value="">All Users</option>
                            {assignmentEmployees.map((employee) => (
                                <option key={employee.id} value={employee.id}>
                                    {employee.employee_name} ({employee.role_name})
                                </option>
                            ))}
                        </select>
                    </div>
                )}

                {/* DATE FROM */}
                <div className="filter-group">
                    <label className="filter-label">{dateFromLabel}</label>
                    <DateInput className="form-control filter-input" value={filters.date_from || ''} allowFuture onChange={(value) => {
                        if (filters.date_to && value > filters.date_to) {
                            showGlobalError('From Date cannot be later than To Date.');
                            return;
                        }
                        updateFilter('date_from', value);
                    }} aria-label={dateFromLabel} />
                </div>

                {/* DATE TO */}
                <div className="filter-group">
                    <label className="filter-label">{dateToLabel}</label>
                    <DateInput className="form-control filter-input" value={filters.date_to || ''} allowFuture onChange={(value) => {
                        if (filters.date_from && value && value < filters.date_from) {
                            showGlobalError('From Date cannot be later than To Date.');
                            return;
                        }
                        updateFilter('date_to', value);
                    }} aria-label={dateToLabel} />
                </div>

                <div className="filter-group">
                    <label className="filter-label">Updated Date From</label>
                    <DateInput className="form-control filter-input" value={filters.updated_date_from || ''} allowFuture onChange={(value) => {
                        if (filters.updated_date_to && value > filters.updated_date_to) {
                            showGlobalError('Updated Date From cannot be later than Updated Date To.');
                            return;
                        }
                        updateFilter('updated_date_from', value);
                    }} aria-label="Updated Date From" />
                </div>

                <div className="filter-group">
                    <label className="filter-label">Updated Date To</label>
                    <DateInput className="form-control filter-input" value={filters.updated_date_to || ''} allowFuture onChange={(value) => {
                        if (filters.updated_date_from && value && value < filters.updated_date_from) {
                            showGlobalError('Updated Date From cannot be later than Updated Date To.');
                            return;
                        }
                        updateFilter('updated_date_to', value);
                    }} aria-label="Updated Date To" />
                </div>

                {/* VALIDITY */}
                <div className="filter-group">
                    <label className="filter-label">Validity</label>
                    <select className="form-control filter-input" value={filters.validity} onChange={(event) => updateFilter('validity', event.target.value)}>
                        <option value="">All Validity</option>
                        {validities.map((validity) => <option key={validity} value={validity}>{formatValidity(validity)}</option>)}
                    </select>
                </div>

                {/* STATUS */}
                <div className="filter-group">
                    <label className="filter-label">Status</label>
                    <select className="form-control filter-input" value={filters.status} onChange={(event) => updateFilter('status', event.target.value)}>
                        <option value="">All Status</option>
                        {STATUSES.map((status) => <option key={status}>{status}</option>)}
                    </select>
                </div>
                
            </div>
            
            {/* RESET & SEARCH */}
            <div className="table-filter-actions">
                <button type="button" className="btn btn-primary table-filter-btn" onClick={() => load(1, filters)}>
                    <Search size={16} /> Search
                </button>
                <button className="btn btn-secondary table-filter-btn" type="button" onMouseDown={(event) => event.preventDefault()} onClick={resetRenewalFilters}>
                    <RotateCcw size={16} /> Reset
                </button>
            </div>
        </div>
        {canManageRenewalAssignments && (
            <div style={{ display: 'flex', alignItems: 'end', justifyContent: 'space-between', flexWrap: 'wrap', gap: 16, padding: 16, marginBottom: 16, border: '1px solid var(--border-color)', borderRadius: 8 }}>
                <div style={{ display: 'flex', alignItems: 'end', flexWrap: 'wrap', gap: 12 }}>
                    <label className="form-group" style={{ minWidth: 220 }}>
                        <span className="form-label">Renewal Action</span>
                        <select
                            className="form-control"
                            value={assignmentSelectionMode}
                            onChange={(event) => updateAssignmentSelectionMode(event.target.value)}
                            disabled={assigningRenewals || selectingAllRenewals}
                        >
                            {canAssignRenewals && <option value="unassigned">Assign Unassigned Renewals</option>}
                            {canTransferRenewals && <option value="assigned">Transfer Assigned Renewals</option>}
                        </select>
                    </label>
                    <div style={{ display: 'grid', gap: 8, minWidth: 260 }}>
                        <label className="form-label" htmlFor="renewal-assignment-employee">Employee</label>
                        <SearchableDropdown
                            options={assignmentEmployeeOptions}
                            value={selectedEmployeeId}
                            onChange={(value) => setSelectedEmployeeId(String(value || ''))}
                            placeholder={assignmentEmployees.length ? 'Search employees...' : 'No eligible employees'}
                            disabled={!assignmentEmployees.length || assigningRenewals}
                            aria-label="Assign or transfer renewals to employee"
                        />
                    </div>
                </div>
                <div style={{ display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: 12 }}>
                    <span>
                        {selectingAllRenewals
                            ? 'Selecting all filtered renewals...'
                            : `${selectedRenewalIds.size} selected${isTransferMode ? ` · ${selectedAssignedCount} assigned to transfer` : ` · ${selectedUnassignedCount} unassigned to assign`}`}
                    </span>
                    <button
                        type="button"
                        className="btn btn-primary"
                        onClick={assignSelectedRenewals}
                        disabled={assigningRenewals || selectingAllRenewals || !selectedRenewalIds.size || !selectedEmployeeId}
                    >
                        <Users size={16} />
                        {assigningRenewals ? 'Saving...' : isTransferMode ? 'Transfer Selected' : 'Assign Selected'}
                    </button>
                </div>
            </div>
        )}
        <div className="table-container">
            <table>
                <thead>
                    <tr>
                        {canManageRenewalAssignments && (
                            <th>
                                <input
                                    type="checkbox"
                                    aria-label={`Select all ${assignmentSelectionMode} renewals matching current filters`}
                                    checked={allFilteredRenewalsSelected}
                                    onChange={toggleFilteredRenewalSelection}
                                    disabled={loading || selectingAllRenewals || pagination.total === 0}
                                />
                            </th>
                        )}
                        {['Installation Date', 'Updated Date', 'Username', 'Mobile No', 'Vehicle No', 'IMEI No', 'SIM No', 'Device Model', 'Next Renewal Date', 'Platform', 'Validity', 'Total Amount', 'Amount Paid', 'Pending Amount', 'Payment Status', 'SIM Status'].map((heading) => <th key={heading}>{heading}</th>)}
                        {canManageRenewalAssignments && <th>Assigned Employee</th>}
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    {loading ? (
                        <tr><td colSpan={renewalTableColumnCount}>Loading renewals...</td></tr>
                    ) : rows.length === 0 ? (
                        <tr><td colSpan={renewalTableColumnCount}>No renewal records found.</td></tr>
                    ) : rows.map((row) => (
                        <tr key={row.id}>
                            {canManageRenewalAssignments && (
                                <td>
                                    <input
                                        type="checkbox"
                                        aria-label={`Select renewal for ${row.username}`}
                                        checked={selectedRenewalIds.has(Number(row.id))}
                                        onChange={() => toggleRenewalSelection(row)}
                                        disabled={selectingAllRenewals || (assignmentSelectionMode === 'unassigned'
                                            ? row.assigned_user_id !== null
                                            : row.assigned_user_id === null)}
                                    />
                                </td>
                            )}
                            <td>{formatDate(row.installation_date)}</td>
                            <td>{formatDate(row.updated_date)}</td>
                            <td>{display(row.username)}</td>
                            <td>{display(row.primary_mobile_no)}</td>
                            <td>{displayVehicleNo(row)}</td>
                            <td>{display(row.imei_no)}</td>
                            <td>{display(row.sim_no_1)}</td>
                            <td>{display(row.device_model)}</td>
                            <td>{formatDate(row.next_renewal_date)}</td>
                            <td>{display(row.platform_name)}</td>
                            <td>{display(row.validity_months)} Months</td>
                            <td>{Number(row.total_payment_amount || 0) > 0 ? `₹${Number(row.total_payment_amount).toFixed(2)}` : '-'}</td>
                            <td>{Number(row.total_payment_amount || 0) > 0 ? `₹${Number(row.total_amount_paid).toFixed(2)}` : '-'}</td>
                            <td>{Number(row.total_payment_amount || 0) > 0 ? `₹${Number(row.total_amount_pending).toFixed(2)}` : '-'}</td>
                            <td>{row.payment_status ? <span className={`badge ${row.payment_status === 'Paid' ? 'badge-success' : row.payment_status === 'Partially Paid' ? 'badge-warning' : 'badge-danger'}`}>{row.payment_status}</span> : '-'}</td>
                            <td><span className="badge">{display(row.sim_status)}</span></td>
                            {canManageRenewalAssignments && <td>{row.assigned_user_id ? display(row.assigned_employee) : 'Unassigned'}</td>}
                            <td>
                                <div style={{ display: 'flex', gap: 6 }}>
                                    <WhatsAppButton className="btn" mobileNumber={row.primary_mobile_no} recordName={row.username} onClick={() => sendRenewalWhatsApp(row.id)} />
                                    <button className="btn" type="button" title="View" onClick={() => openView(row)}><Eye size={16} /></button>
                                    {canEditRenewal && <button className="btn" type="button" title="Edit" onClick={() => openEdit(row)}><Pencil size={16} /></button>}
                                    {canRequestRenewalUndo && row.undo_history_id && <button className="btn" type="button" title="Undo Renewal" aria-label={`Undo renewal for ${row.vehicle_no}`} onClick={() => { setUndoTarget(row); setUndoReason(''); }}><Undo2 size={16} /></button>}
                                    {canDeleteRenewal && <button className="btn btn-danger" type="button" title="Delete" onClick={() => { setDeleteTarget(row); setModal('delete'); }}><Trash2 size={16} /></button>}
                                </div>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
        <Pagination currentPage={pagination.page} totalItems={pagination.total} pageSize={pagination.page_size} onPageChange={(page) => load(page, filters)} onPageSizeChange={updatePageSize} itemName="renewals" />
    </div>

    <Modal isOpen={modal === 'view'} onClose={() => setModal(null)} title="Renewal Details" maxWidth="900px" footer={<><button className="btn" type="button" onClick={openHistory}><History size={16} /> View History</button>{canEditRenewal && <button className="btn btn-primary" type="button" onClick={() => openEdit(selected)}>Edit</button>}</>}>
        {selected && <><InfoSection title="Customer Details" record={selected} fields={ [['Username', 'username'], ['Mobile No', 'primary_mobile_no'], ['Secondary Mobile No', 'secondary_mobile_no'], ['Email', 'email'], ['Location', 'location'], ['Pincode', 'pincode'], ['Platform', 'platform_name']]} /><InfoSection title="Vehicle / SIM Details" record={selected} fields={ [['Vehicle No', 'vehicle_no'], ['Vehicle Type', 'vehicle_type'], ['IMEI No', 'imei_no'], ['SIM No', 'sim_no_1'], ['SIM No 2', 'sim_no_2'], ['Device Model', 'device_model'], ['Validity', 'validity_months']]} /><InfoSection title="Installation Details" record={selected} fields={ [['Installation Person', 'installation_person'], ['Installation Person Type', 'installation_person_type'], ['Lead Closure', 'lead_closure'], ['Installation Date', 'installation_date', true]]} /><InfoSection title="Renewal Details" record={selected} fields={renewalDetailFields} /></>}
    </Modal>

    <Modal isOpen={modal === 'history'} onClose={() => setModal('view')} title="Renewal History" maxWidth="1450px"><div className="table-container"><table><thead><tr>{['Date', 'Action', 'Old Status', 'New Status', 'Old Validity', 'New Validity', 'Old Renewal Date', 'New Renewal Date', 'Amount', 'Paid', 'Pending', 'Payment Mode', 'Payment Date', 'Transaction ID', 'Changed By', 'Undone At', 'Undone By', 'Undo Reason'].map((heading) => <th key={heading}>{heading}</th>)}</tr></thead><tbody>{historyLoading ? <tr><td colSpan="18">Loading renewal history...</td></tr> : history.length ? history.map((item) => <tr key={item.id}><td>{formatDateTime(item.created_at || item.action_date)}</td><td>{item.action_type}</td><td>{display(item.old_status)}</td><td>{display(item.new_status)}</td><td>{display(item.old_validity_months)}</td><td>{display(item.new_validity_months)}</td><td>{formatDate(item.old_renewal_date)}</td><td>{formatDate(item.new_renewal_date)}</td><td>{display(item.payment_amount)}</td><td>{display(item.amount_paid)}</td><td>{display(item.amount_pending)}</td><td>{display(item.payment_mode)}</td><td>{formatDate(item.payment_date)}</td><td>{display(item.transaction_id)}</td><td>{display(item.changed_by_name)}</td><td>{formatDateTime(item.undone_at)}</td><td>{display(item.undone_by_name)}</td><td>{display(item.undo_reason)}</td></tr>) : <tr><td colSpan="18">No history found.</td></tr>}</tbody></table></div><Pagination currentPage={historyPagination.page} totalItems={historyPagination.total} pageSize={historyPagination.page_size} onPageChange={(page) => setHistoryPagination((current) => ({ ...current, page }))} onPageSizeChange={(page_size) => setHistoryPagination((current) => ({ ...current, page: 1, page_size }))} itemName="history records" /></Modal>

    <Modal isOpen={modal === 'edit'} onClose={closeActionModal} title={`Renewal Action - ${selected?.username || ''}`} maxWidth="1100px" className="renewal-edit-modal" footer={<><button className="btn" type="button" disabled={saving || requireRenewalSubmit} onClick={closeActionModal}>Cancel</button><button className="btn btn-primary" type="button" disabled={saving} onClick={executeAction}>{saving ? 'Submitting...' : 'Submit for Verification'}</button></>}>
        {selected && <>
            <div className="alert alert-info" role="note">Changes remain pending and will apply only after Super Admin verification.</div>
            <InfoSection title="Customer Details" record={selected} fields={[['Username', 'username'], ['Mobile No', 'primary_mobile_no'], ['Secondary Mobile No', 'secondary_mobile_no'], ['Email', 'email'], ['Location', 'location'], ['Pincode', 'pincode'], ['Platform', 'platform_name']]} />
            <InfoSection title="Vehicle / SIM Details" record={selected} fields={[['Vehicle No', 'vehicle_no'], ['Vehicle Type', 'vehicle_type'], ['IMEI No', 'imei_no'], ['SIM No', 'sim_no_1'], ['SIM No 2', 'sim_no_2'], ['Device Model', 'device_model'], ['Validity', 'validity_months']]} />
            <ModalSection title="Installation Details">
                <ModalGrid>
                    <Field label="Installation Person"><input className="form-control" value={selected.installation_person || ''} readOnly /></Field>
                    <Field label="Installation Person Type"><input className="form-control" value={selected.installation_person_type || ''} readOnly /></Field>
                    <Field label="Lead Closure"><input className="form-control" value={selected.lead_closure || ''} readOnly /></Field>
                    <Field label="Installation Date"><DateInput className="form-control" value={form.installation_date} onChange={(value) => setForm({ ...form, installation_date: value })} allowFuture /></Field>
                </ModalGrid>
                {!form.action && form.installation_date && form.validity_months && calculatedDate !== '-' && (
                    <div style={{ marginTop: 12, padding: '9px 12px', background: '#f0fdf4', border: '1px solid #bbf7d0', borderRadius: 6, fontSize: 13, color: '#15803d' }}>
                        New Renewal Date: <strong>{formatDate(calculatedDate)}</strong> (installation date + {form.validity_months} months)
                    </div>
                )}
            </ModalSection>
            <InfoSection title="Current Renewal Details" record={selected} fields={renewalDetailFields} />
        </>}
        <ModalSection title="Actions">
            <div className="renewal-action-options" style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 10 }}>
                {availableActions.map((action) => (
                    <label className="renewal-action-option" key={action} style={{ display: 'flex', alignItems: 'center', gap: 8, cursor: 'pointer' }}>
                        <input type="checkbox" checked={form.action === action} onChange={() => {
                            const nextAction = form.action === action ? '' : action;
                            setForm((current) => ({ ...current, action: nextAction }));
                        }} />
                        <span>{action}</span>
                    </label>
                ))}
            </div>
        </ModalSection>
        {form.action === 'Reactivate SIM' ? (
            <ModalSection title="Reactivation Details">
                <ModalGrid>
                    <Field label="Reactivation Date *"><DateInput className="form-control" required value={form.reactivation_date} onChange={(value) => setForm({ ...form, reactivation_date: value })} allowFuture /></Field>
                    <Field label="Previous Expiry Date"><input className="form-control" readOnly value={formatDate(selected?.next_renewal_date)} /></Field>
                    <Field label="Validity *"><select className="form-control" value={form.validity_months} onChange={(event) => setForm({ ...form, validity_months: event.target.value })}><option value="">Select validity</option>{validities.map((validity) => <option key={validity} value={validity}>{formatValidity(validity)}</option>)}</select></Field>
                    <Field label="Next Expiry / Renewal Date"><input className="form-control" readOnly value={formatDate(calculatedDate)} /></Field>
                    <Field label="Remarks"><input className="form-control" value={form.notes} onChange={(event) => setForm({ ...form, notes: event.target.value })} /></Field>
                </ModalGrid>
            </ModalSection>
        ) : form.action === 'Renew SIM' ? (
            <ModalSection title="Renewal Details">
                <ModalGrid>
                    <Field label="Renewal Due Date"><input className="form-control" readOnly value={formatDate(selected?.next_renewal_date)} /></Field>
                    <Field label="Validity *"><select className="form-control" value={form.validity_months} onChange={(event) => setForm({ ...form, validity_months: event.target.value })}><option value="">Select validity</option>{validities.map((validity) => <option key={validity} value={validity}>{formatValidity(validity)}</option>)}</select></Field>
                    <Field label="Next Renewal Date"><input className="form-control" readOnly value={formatDate(calculatedDate)} /></Field>
                </ModalGrid>
            </ModalSection>
        ) : form.action === 'Safe Custody' ? (
            <ModalSection title="Safe Custody Details">
                <ModalGrid>
                    <Field label="Previous Expiry Date"><input className="form-control" readOnly value={formatDate(selected?.next_renewal_date)} /></Field>
                    <Field label="Safe Custody Date *"><DateInput className="form-control" required value={form.action_date} onChange={(value) => setForm({ ...form, action_date: value })} allowFuture /></Field>
                    <Field label="Remarks"><input className="form-control" value={form.notes} onChange={(event) => setForm({ ...form, notes: event.target.value })} /></Field>
                </ModalGrid>
            </ModalSection>
        ) : form.action === 'Deactivate SIM' ? (
            <ModalSection title="Deactivate SIM">
                <p style={{ margin: 0 }}>Confirm the Deactivate SIM action to continue.</p>
            </ModalSection>
        ) : <p>Select an action to continue.</p>}
        {['Renew SIM', 'Reactivate SIM'].includes(form.action) && (
            <ModalSection title="Payment">
                <ModalGrid>
                    <Field label={`${form.action === 'Renew SIM' ? 'Renewal' : 'Reactivation'} Total Amount *`}><input className="form-control" type="number" min="0.01" step="0.01" value={form.payment_amount} onChange={(event) => setForm({ ...form, payment_amount: event.target.value })} /></Field>
                    <Field label="Amount Paid"><input className="form-control" readOnly value={amountPaid.toFixed(2)} /></Field>
                    <Field label="Pending Amount"><input className="form-control" readOnly value={pending.toFixed(2)} /></Field>
                    <Field label="Payment Status"><input className="form-control" readOnly value={paymentStatus} /></Field>
                </ModalGrid>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12, margin: '18px 0 12px' }}>
                    <div>
                        <strong>Transaction Entries</strong>
                        <small style={{ display: 'block', color: '#64748b' }}>Amount Paid is the total allocated to this vehicle. For another vehicle, choose Existing Transaction to use the remaining balance.</small>
                    </div>
                    <button className="btn btn-secondary" type="button" onClick={addPaymentEntry} disabled={saving}>Add transaction</button>
                </div>
                {paymentEntries.map((entry, index) => (
                    <div className="renewal-payment-entry-grid" key={entry.request_key}>
                        <Field label="Transaction Type *" className="renewal-payment-entry-type">
                            <select className="form-control" value={entry.transaction_type} onChange={(event) => updatePaymentEntry(index, 'transaction_type', event.target.value)} disabled={saving}>
                                <option value="shared_new">New Transaction</option>
                                <option value="shared_existing">Existing Transaction</option>
                                <option value="none">Cash - No Transaction ID</option>
                            </select>
                        </Field>
                        <Field label={`Transaction ID${entry.payment_mode !== 'Cash' ? ' *' : ''}`} className="renewal-payment-entry-id">
                            <input className="form-control" type="text" inputMode="numeric" maxLength={6} pattern="[0-9]{6}" value={entry.transaction_id} onChange={(event) => updatePaymentEntry(index, 'transaction_id', event.target.value.replace(/\D/g, '').slice(0, 6))} onBlur={() => lookupSharedRenewalTransaction(index)} placeholder={entry.payment_mode === 'Cash' ? 'Optional for cash' : '6-digit ID'} disabled={saving} />
                        </Field>
                        <Field label="Payment Mode *" className="renewal-payment-entry-mode">
                            <select className="form-control" value={entry.payment_mode} onChange={(event) => updatePaymentEntry(index, 'payment_mode', event.target.value)} disabled={saving || entry.transaction_type === 'none' || (entry.transaction_type === 'shared_existing' && Boolean(entry.lookup))}>
                                <option value="">Select mode</option>
                                {PAYMENT_MODES.filter((mode) => !['shared_new', 'shared_existing'].includes(entry.transaction_type) || mode !== 'Cash')
                                    .map((mode) => <option key={mode} value={mode}>{mode}</option>)}
                            </select>
                        </Field>
                        {entry.transaction_type === 'shared_new' && (
                            <Field label="Original Transaction Amount *" className="renewal-payment-entry-original">
                                <input className="form-control" type="number" min="0.01" step="0.01" value={entry.original_transaction_amount} onChange={(event) => updatePaymentEntry(index, 'original_transaction_amount', event.target.value)} disabled={saving} />
                            </Field>
                        )}
                        {entry.transaction_type === 'shared_existing' && (
                            <Field label="Original Transaction Amount" className="renewal-payment-entry-original">
                                <input className="form-control" type="number" value={entry.lookup ? Number(entry.lookup.original_amount).toFixed(2) : ''} readOnly />
                            </Field>
                        )}
                        <Field label={['shared_new', 'shared_existing'].includes(entry.transaction_type) ? 'Amount Allocated to This Vehicle *' : 'Amount *'} className={`renewal-payment-entry-allocated${entry.transaction_type === 'none' ? ' renewal-payment-entry-allocated-full' : ''}`}>
                            <input className="form-control" type="number" min="0" step="0.01" value={entry.amount} onChange={(event) => updatePaymentEntry(index, 'amount', event.target.value)} disabled={saving} />
                            {entry.transaction_type === 'shared_new'
                                && Number(entry.original_transaction_amount) > 0
                                && Number(entry.amount) > 0 && (
                                    <small style={{ color: '#64748b' }}>
                                        Remaining after this allocation: ₹{Math.max(0, Number(entry.original_transaction_amount) - Number(entry.amount)).toFixed(2)}
                                    </small>
                                )}
                            {entry.transaction_type === 'shared_existing' && entry.lookup && Number(entry.amount) > 0 && (
                                <small style={{ color: '#64748b' }}>
                                    Available before this allocation: ₹{Number(entry.lookup.available_balance).toFixed(2)} · Remaining after this allocation: ₹{Math.max(0, Number(entry.lookup.available_balance) - Number(entry.amount)).toFixed(2)}
                                </small>
                            )}
                            {entry.transaction_type === 'shared_existing' && entry.lookup && Number(entry.amount) <= 0 && (
                                <small style={{ color: '#64748b' }}>
                                    Remaining transaction balance: ₹{Number(entry.lookup.available_balance).toFixed(2)}
                                </small>
                            )}
                        </Field>
                        <Field label="Payment Date *" className="renewal-payment-entry-date">
                            <DateInput className="form-control" value={entry.payment_date} onChange={(value) => updatePaymentEntry(index, 'payment_date', value)} allowFuture />
                        </Field>
                        {entry.transaction_type === 'shared_existing' && entry.lookup && (
                            <div className="renewal-payment-entry-full renewal-payment-entry-meta" style={{ display: 'flex', flexWrap: 'wrap', gap: 12, color: '#475569', fontSize: 13 }}>
                                <span>Already allocated: ₹{Number(entry.lookup.already_allocated).toFixed(2)}</span>
                            </div>
                        )}
                        {entry.lookup_error && <small className="renewal-payment-entry-full renewal-payment-entry-meta" style={{ color: '#dc2626' }}>{entry.lookup_error}</small>}
                        {paymentEntries.length > 1 && <div className="renewal-payment-entry-full renewal-payment-entry-remove" style={{ display: 'flex', justifyContent: 'flex-end' }}><button className="btn btn-danger" type="button" onClick={() => removePaymentEntry(index)} disabled={saving}>Remove transaction</button></div>}
                    </div>
                ))}
            </ModalSection>
        )}
        {oldRenewalPending > 0 && (
            <ModalSection title="Close Old Renewal Pending Payment">
                <label style={{ display: 'flex', alignItems: 'center', gap: 8, marginBottom: closeOldRenewalPayment ? 14 : 0, cursor: 'pointer' }}>
                    <input type="checkbox" checked={closeOldRenewalPayment} onChange={(event) => {
                        const checked = event.target.checked;
                        setCloseOldRenewalPayment(checked);
                        setOldRenewalPayment({
                            amount_paid: checked ? oldRenewalPending.toFixed(2) : '',
                            payment_mode: '',
                            payment_date: localDateToday(),
                            transaction_id: ''
                        });
                    }} />
                    <span>Close Old Renewal Payment</span>
                </label>
                {closeOldRenewalPayment && <ModalGrid>
                    <Field label="Old Renewal Outstanding"><input className="form-control" readOnly value={`₹${oldRenewalPending.toFixed(2)}`} /></Field>
                    <Field label="Amount to Pay *"><input className="form-control" type="number" min="0.01" max={oldRenewalPending} step="0.01" value={oldRenewalPayment.amount_paid} onChange={(event) => setOldRenewalPayment({ ...oldRenewalPayment, amount_paid: event.target.value })} /><small>Outstanding after payment: ₹{oldRenewalRemaining.toFixed(2)}</small></Field>
                    <Field label="Payment Mode *"><select className="form-control" value={oldRenewalPayment.payment_mode} onChange={(event) => setOldRenewalPayment({ ...oldRenewalPayment, payment_mode: event.target.value })}><option value="">Select mode</option>{PAYMENT_MODES.map((mode) => <option key={mode} value={mode}>{mode}</option>)}</select></Field>
                    <Field label="Payment Date *"><DateInput className="form-control" value={oldRenewalPayment.payment_date} onChange={(value) => setOldRenewalPayment({ ...oldRenewalPayment, payment_date: value })} allowFuture /></Field>
                    <Field label={`Transaction ID${oldRenewalPayment.payment_mode !== 'Cash' ? ' *' : ''}`}>
                        <input
                            className="form-control"
                            type="text"
                            inputMode="numeric"
                            maxLength={6}
                            pattern="[0-9]{6}"
                            value={oldRenewalPayment.transaction_id}
                            onChange={(event) => {
                                setOldRenewalPayment({ ...oldRenewalPayment, transaction_id: event.target.value.replace(/\D/g, '').slice(0, 6) });
                                setOldRenewalTransactionError('');
                            }}
                            onBlur={checkOldRenewalTransaction}
                        />
                        {oldRenewalTransactionError && (
                            <small style={{ color: '#dc2626' }}>{oldRenewalTransactionError}</small>
                        )}
                    </Field>
                    <div style={{ display: 'flex', alignItems: 'flex-end' }}><button className="btn btn-primary" type="button" disabled={saving} onClick={recordOldRenewalPayment}>{saving ? 'Submitting...' : 'Submit Old Payment for Verification'}</button></div>
                </ModalGrid>}
            </ModalSection>
        )}
    </Modal>
    <Modal isOpen={modal === 'delete'} onClose={() => setModal(null)} title="Delete Renewal" maxWidth="460px" footer={<><button className="btn" type="button" onClick={() => setModal(null)}>Cancel</button><button className="btn btn-danger" type="button" disabled={saving} onClick={deleteRenewal}>{saving ? 'Submitting...' : 'Submit for Verification'}</button></>}><p>This renewal record will be deleted only after Super Admin verification. Submit the deletion request?</p></Modal>
    <Modal isOpen={Boolean(undoTarget)} onClose={() => { if (!undoing) setUndoTarget(null); }} title="Undo Renewal" maxWidth="560px" footer={<><button className="btn" type="button" disabled={undoing} onClick={() => setUndoTarget(null)}>Cancel</button><button className="btn btn-danger" type="button" disabled={undoing || !undoReason.trim()} onClick={undoRenewal}>{undoing ? 'Submitting...' : 'Submit Undo for Verification'}</button></>}>
        {undoTarget && <div>
            <p>The previous renewal state will be restored only after verification. Submit this reversal request only if this specific transaction should be undone.</p>
            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 10, marginBottom: 16 }}>
                <div><strong>Customer</strong><div>{undoTarget.customer_record_id ? `Customer #${undoTarget.customer_record_id}` : '-'}</div></div>
                <div><strong>Username</strong><div>{display(undoTarget.username)}</div></div>
                <div><strong>Mobile</strong><div>{display(undoTarget.primary_mobile_no)}</div></div>
                <div><strong>Vehicle</strong><div>{displayVehicleNo(undoTarget)}</div></div>
                <div><strong>SIM</strong><div>{display(undoTarget.sim_no_1)}</div></div>
                <div><strong>Current renewal date</strong><div>{formatDate(undoTarget.next_renewal_date)}</div></div>
                <div><strong>Current validity</strong><div>{display(undoTarget.validity_months)} months</div></div>
            </div>
            <Field label="Reason for undo"><textarea className="form-control" rows="3" value={undoReason} onChange={(event) => setUndoReason(event.target.value)} maxLength={500} required /></Field>
        </div>}
    </Modal>
    <Modal isOpen={modal === 'confirm'} onClose={() => setModal('edit')} title={form.action}><p>{form.action === 'Deactivate SIM' ? 'Submit this SIM deactivation for Super Admin verification?' : 'Submit moving this SIM to Safe Custody (without changing its saved expiry date) for Super Admin verification?'}</p><div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8 }}><button className="btn" type="button" onClick={() => setModal('edit')}>Cancel</button><button className="btn btn-danger" type="button" disabled={saving} onClick={saveAction}>{saving ? 'Submitting...' : 'Submit for Verification'}</button></div></Modal>
    {confirmationDialog}
    </div>;
};

export default RenewalsPage;