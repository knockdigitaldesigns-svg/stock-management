import { useEffect, useMemo, useRef, useState } from 'react';
import { Download, Eye, History, Pencil, RotateCcw, Trash2, Search, ChevronDown, Undo2 } from 'lucide-react';
import * as XLSX from 'xlsx';
import { jsPDF } from 'jspdf';
import autoTable from 'jspdf-autotable';
import { useLocation } from 'react-router-dom';
import api from '../../services/api';
import Modal from '../../components/Modal/Modal';
import Pagination from '../../components/Pagination/Pagination';
import DateInput from '../../components/DateInput';
import SimStatusSummaryCards from '../../components/SimStatusSummaryCards/SimStatusSummaryCards';
import { showGlobalError } from '../../context/ErrorContext';
import { usePaymentModes } from '../../constants/paymentModes';
import { useAuth } from '../../context/AuthContext';
import { formatDate, formatDateTime } from '../../utils/date';
import WhatsAppButton from '../../components/WhatsAppButton/WhatsAppButton';
import './renewalspage.css';

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const STATUSES = ['Active', 'Deactive', 'Expired', 'Safe Custody'];
const EMPTY_FILTERS = { search: '', customer_id: '', date_from: '', date_to: '', validity: '', status: '' };
const EMPTY_FORM = { action: '', action_date: '', reactivation_date: '', validity_months: '', payment_amount: '', amount_paid: '0', payment_status: 'Not Paid', payment_mode: '', payment_date: '', transaction_id: '', notes: '', expired_to_safe_days: '', safe_to_deactive_days: '', installation_date: '' };

const display = (value) => value === null || value === undefined || value === '' ? '-' : value;
const formatExportDate = (value) => value ? formatDate(value) : '';
const protectSpreadsheetValue = (value) => {
    if (typeof value !== 'string') return value ?? '';
    return /^[\t\r\n ]*[=+\-@]/.test(value) ? `'${value}` : value;
};
const formatValidity = (value) => `${value} ${Number(value) === 1 ? 'Month' : 'Months'}`;
const localDateToday = () => {
    const date = new Date();
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
};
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
const Field = ({ label, children }) => <label className="form-group"><span className="form-label">{label}</span>{children}</label>;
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
const InfoSection = ({ title, fields, record, inputStyle = false, onChange }) => <section style={{ marginBottom: 16, padding: 16, border: '1px solid #e2e8f0', borderRadius: 10, background: '#fff' }}><h4 style={{ margin: '0 0 14px', borderBottom: '1px solid #e2e8f0', paddingBottom: 9, color: '#17243b', fontSize: 14, fontWeight: 700 }}>{title}</h4><div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 12 }}>{fields.map(([label, key, isDate]) => { const rawValue = isDate ? formatDate(record?.[key]) : key === 'validity_months' && record?.[key] ? formatValidity(record[key]) : display(record?.[key]); const inputValue = isDate ? String(record?.[key] || '').slice(0, 10) : String(record?.[key] ?? ''); const handleChange = (value) => onChange ? onChange(key, value) : (record[key] = value); return <div key={key}><strong>{label}</strong>{inputStyle ? isDate ? <DateInput className="form-control" value={inputValue} onChange={handleChange} allowFuture /> : <input className="form-control" type="text" defaultValue={inputValue} readOnly={false} onChange={(event) => handleChange(event.target.value)} /> : <div>{rawValue}</div>}</div>; })}</div></section>;

const RenewalsPage = () => {
    const PAYMENT_MODES = usePaymentModes();
    const location = useLocation();
    const { currentUser } = useAuth();
    const roleName = typeof currentUser?.role === 'string'
        ? currentUser.role
        : currentUser?.role?.name || currentUser?.role_name || '';
    const isSuperAdmin = String(roleName).trim().toLowerCase().replace(/[\s_-]/g, '') === 'superadmin';
    const exportMenuRef = useRef(null);
    const [rows, setRows] = useState([]);
    const [filters, setFilters] = useState(() => {
        const status = new URLSearchParams(location.search).get('status') || '';
        return STATUSES.includes(status) ? { ...EMPTY_FILTERS, status } : EMPTY_FILTERS;
    });
    const [validities, setValidities] = useState([]);
    const [customers, setCustomers] = useState([]);
    const [summaryCounts, setSummaryCounts] = useState(null);
    const [summaryLoading, setSummaryLoading] = useState(true);
    const [summaryError, setSummaryError] = useState('');
    const [years, setYears] = useState([]);
    const [pagination, setPagination] = useState({ page: 1, page_size: 10, total: 0 });
    const [loading, setLoading] = useState(true);
    const [modal, setModal] = useState(null);
    const [selected, setSelected] = useState(null);
    const [history, setHistory] = useState([]);
    const [historyPagination, setHistoryPagination] = useState({ page: 1, page_size: 10, total: 0 });
    const [historyLoading, setHistoryLoading] = useState(false);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const [sendingWhatsappId, setSendingWhatsappId] = useState(null);
    const [exporting, setExporting] = useState(false);
    const [exportMenuOpen, setExportMenuOpen] = useState(false);
    const [exportNotice, setExportNotice] = useState('');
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

    useEffect(() => { load(1, filters); }, [filters.search, filters.customer_id, filters.date_from, filters.date_to, filters.validity, filters.status]);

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
    const pending = Math.max(0, Number(form.payment_amount || 0) - Number(form.amount_paid || 0));
    const paymentStatus = Number(form.amount_paid || 0) <= 0 ? 'Not Paid' : Number(form.amount_paid || 0) < Number(form.payment_amount || 0) ? 'Partially Paid' : 'Paid';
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

    const updateFilter = (key, value) => setFilters((current) => ({ ...current, [key]: value }));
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
                'Renewal / Expiry Date',
                'Renewal Status',
                'Installation Person',
                'Dealer Name'
            ];
            const dataRows = records.map((record, index) => [
                index + 1,
                record.username || '',
                record.primary_mobile_no || '',
                record.vehicle_no || '',
                [
                    record.device_model ? `Device: ${record.device_model}` : '',
                    record.imei_no ? `IMEI: ${record.imei_no}` : ''
                ].filter(Boolean).join(' / '),
                record.sim_no_1 || '',
                record.sim_no_2 || '',
                formatExportDate(record.installation_date),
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
                worksheet['!cols'] = [8, 24, 16, 18, 30, 18, 18, 18, 20, 18, 24, 24].map((wch) => ({ wch }));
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
    const openEdit = async (row) => {
        try {
            const response = await api.get(`/renewals/view.php?renewal_id=${row.id}`);
            const renewal = response.data?.data?.renewal || row;
            setSelected(renewal);
            setForm({ ...EMPTY_FORM, action_date: localDateToday(), payment_date: localDateToday(), validity_months: renewal.validity_months || '', action: '', expired_to_safe_days: renewal.expired_to_safe_days ?? '', safe_to_deactive_days: renewal.safe_to_deactive_days ?? '', installation_date: String(renewal.installation_date || '').slice(0, 10) });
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
            await api.post('/renewals/undo.php', {
                renewal_id: Number(undoTarget.id),
                history_id: Number(undoTarget.undo_history_id),
                reason: undoReason.trim()
            });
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
        setModal(null);
        setForm(EMPTY_FORM);
        setCloseOldRenewalPayment(false);
        setOldRenewalPayment({ amount_paid: '', payment_mode: '', payment_date: '', transaction_id: '' });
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
            if (form.amount_paid === '' || form.amount_paid === null || form.amount_paid === undefined) {
                showGlobalError('Please enter Amount Paid.');
                return;
            }
            if (!Number.isFinite(Number(form.amount_paid)) || Number(form.amount_paid) < 0) {
                showGlobalError('Amount Paid cannot be negative.');
                return;
            }
            if (Number(form.amount_paid) > Number(form.payment_amount || 0)) {
                showGlobalError('Amount Paid cannot exceed Total Amount.');
                return;
            }
            if (Number(form.amount_paid) > 0 && !form.payment_mode) {
                showGlobalError('Please select a Payment Mode.');
                return;
            }
            if (Number(form.amount_paid) > 0 && !form.payment_date) {
                showGlobalError('Please select the Payment Date.');
                return;
            }
            if (Number(form.amount_paid) > 0 && form.payment_mode !== 'Cash' && !form.transaction_id) {
                showGlobalError('Please enter Transaction ID.');
                return;
            }
            if (form.transaction_id && !/^[0-9]{6}$/.test(form.transaction_id)) {
                showGlobalError('Transaction ID must contain exactly 6 digits.');
                return;
            }
        }
        try {
            setSaving(true);
            await api.post('/renewals/action.php', {
                ...form,
                action_type: form.action,
                renewal_id: selected.id,
                payment_amount: Number(form.payment_amount || 0),
                amount_paid: Number(form.amount_paid || 0),
                payment_status: paymentStatus,
                expired_to_safe_days: Number(form.expired_to_safe_days),
                safe_to_deactive_days: Number(form.safe_to_deactive_days),
                installation_date: form.installation_date
            });
            setModal(null);
            setForm(EMPTY_FORM);
            await load(pagination.page, filters);
        } catch (error) { showGlobalError(error.response?.data?.message || error.message || 'Renewal action failed.'); }
        finally { setSaving(false); }
    };
    const recordOldRenewalPayment = async () => {
        if (!selected) return;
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
            await api.post('/renewals/action.php', {
                renewal_id: selected.id,
                action_type: 'Renewal Payment',
                previous_pending_payment: oldRenewalPayment
            });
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
            await api.delete(`/renewals/delete.php?id=${deleteTarget.id}`);
            setDeleteTarget(null);
            setModal(null);
            await load(Math.min(pagination.page, Math.max(1, Math.ceil((pagination.total - 1) / pagination.page_size))), filters);
        } catch (error) { showGlobalError(error.response?.data?.message || error.message || 'Failed to delete renewal.'); }
        finally { setSaving(false); }
    };
    const normalizedStatus = String(selected?.sim_status || '').trim().toLowerCase().replace(/[\s_-]/g, '');
    const availableActions = ['deactive', 'deactivated'].includes(normalizedStatus)
        ? ['Reactivate SIM']
        : normalizedStatus === 'safecustody'
            ? ['Renew SIM', 'Deactivate SIM']
            : ['active', 'expired'].includes(normalizedStatus)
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
        <SimStatusSummaryCards
            counts={summaryCounts}
            loading={summaryLoading}
            error={summaryError}
            selectedStatus={filters.status}
            onSelectStatus={(status) => setFilters((current) => ({ ...current, status }))}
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

                {/* DATE FROM */}
                <div className="filter-group">
                    <label className="filter-label">Renewal Date From</label>
                    <DateInput className="form-control filter-input" value={filters.date_from || ''} allowFuture onChange={(value) => {
                        if (filters.date_to && value > filters.date_to) {
                            showGlobalError('From Date cannot be later than To Date.');
                            return;
                        }
                        updateFilter('date_from', value);
                    }} aria-label="Renewal Date From" />
                </div>

                {/* DATE TO */}
                <div className="filter-group">
                    <label className="filter-label">Renewal Date To</label>
                    <DateInput className="form-control filter-input" value={filters.date_to || ''} allowFuture onChange={(value) => {
                        if (filters.date_from && value && value < filters.date_from) {
                            showGlobalError('From Date cannot be later than To Date.');
                            return;
                        }
                        updateFilter('date_to', value);
                    }} aria-label="Renewal Date To" />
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
                <button className="btn btn-secondary table-filter-btn" type="button" onClick={() => setFilters(EMPTY_FILTERS)}>
                    <RotateCcw size={16} /> Reset
                </button>
            </div>
        </div>
        <div className="table-container"><table><thead><tr>{['Installation Date', 'Username', 'Mobile No', 'Vehicle No', 'IMEI No', 'SIM No', 'Device Model', 'Next Renewal Date', 'Platform', 'Validity', 'Total Amount', 'Amount Paid', 'Pending Amount', 'Payment Status', 'SIM Status', 'Actions'].map((heading) => <th key={heading}>{heading}</th>)}</tr></thead><tbody>{loading ? <tr><td colSpan="16">Loading renewals...</td></tr> : rows.length === 0 ? <tr><td colSpan="16">No renewal records found.</td></tr> : rows.map((row) => <tr key={row.id}><td>{formatDate(row.installation_date)}</td><td>{display(row.username)}</td><td>{display(row.primary_mobile_no)}</td><td>{display(row.vehicle_no)}</td><td>{display(row.imei_no)}</td><td>{display(row.sim_no_1)}</td><td>{display(row.device_model)}</td><td>{formatDate(row.next_renewal_date)}</td><td>{display(row.platform_name)}</td><td>{display(row.validity_months)} Months</td><td>{Number(row.total_payment_amount || 0) > 0 ? `₹${Number(row.total_payment_amount).toFixed(2)}` : '-'}</td><td>{Number(row.total_payment_amount || 0) > 0 ? `₹${Number(row.total_amount_paid).toFixed(2)}` : '-'}</td><td>{Number(row.total_payment_amount || 0) > 0 ? `₹${Number(row.total_amount_pending).toFixed(2)}` : '-'}</td><td>{row.payment_status ? <span className={`badge ${row.payment_status === 'Paid' ? 'badge-success' : row.payment_status === 'Partially Paid' ? 'badge-warning' : 'badge-danger'}`}>{row.payment_status}</span> : '-'}</td><td><span className="badge">{display(row.sim_status)}</span></td><td><div style={{ display: 'flex', gap: 6 }}><WhatsAppButton className="btn" mobileNumber={row.primary_mobile_no} recordName={row.username} onClick={() => sendRenewalWhatsApp(row.id)} /><button className="btn" type="button" title="View" onClick={() => openView(row)}><Eye size={16} /></button><button className="btn" type="button" title="Edit" onClick={() => openEdit(row)}><Pencil size={16} /></button>{isSuperAdmin && row.undo_history_id && <button className="btn" type="button" title="Undo Renewal" aria-label={`Undo renewal for ${row.vehicle_no}`} onClick={() => { setUndoTarget(row); setUndoReason(''); }}><Undo2 size={16} /></button>}<button className="btn btn-danger" type="button" title="Delete" onClick={() => { setDeleteTarget(row); setModal('delete'); }}><Trash2 size={16} /></button></div></td></tr>)}</tbody></table></div>
        <Pagination currentPage={pagination.page} totalItems={pagination.total} pageSize={pagination.page_size} onPageChange={(page) => load(page, filters)} onPageSizeChange={updatePageSize} itemName="renewals" />
    </div>

    <Modal isOpen={modal === 'view'} onClose={() => setModal(null)} title="Renewal Details" maxWidth="900px" footer={<><button className="btn" type="button" onClick={openHistory}><History size={16} /> View History</button><button className="btn btn-primary" type="button" onClick={() => openEdit(selected)}>Edit</button></>}>
        {selected && <><InfoSection title="Customer Details" record={selected} fields={[['Username', 'username'], ['Mobile No', 'primary_mobile_no'], ['Secondary Mobile No', 'secondary_mobile_no'], ['Email', 'email'], ['Location', 'location'], ['Pincode', 'pincode'], ['Platform', 'platform_name']]} /><InfoSection title="Vehicle / SIM Details" record={selected} fields={[['Vehicle No', 'vehicle_no'], ['Vehicle Type', 'vehicle_type'], ['IMEI No', 'imei_no'], ['SIM No', 'sim_no_1'], ['SIM No 2', 'sim_no_2'], ['Device Model', 'device_model'], ['Validity', 'validity_months']]} /><InfoSection title="Installation Details" record={selected} fields={[['Installation Person', 'installation_person'], ['Installation Person Type', 'installation_person_type'], ['Lead Closure', 'lead_closure'], ['Installation Date', 'installation_date', true]]} /><InfoSection title="Renewal Details" record={selected} fields={renewalDetailFields} /></>}
    </Modal>

    <Modal isOpen={modal === 'history'} onClose={() => setModal('view')} title="Renewal History" maxWidth="1450px"><div className="table-container"><table><thead><tr>{['Date', 'Action', 'Old Status', 'New Status', 'Old Validity', 'New Validity', 'Old Renewal Date', 'New Renewal Date', 'Amount', 'Paid', 'Pending', 'Payment Mode', 'Payment Date', 'Transaction ID', 'Changed By', 'Undone At', 'Undone By', 'Undo Reason'].map((heading) => <th key={heading}>{heading}</th>)}</tr></thead><tbody>{historyLoading ? <tr><td colSpan="18">Loading renewal history...</td></tr> : history.length ? history.map((item) => <tr key={item.id}><td>{formatDateTime(item.created_at || item.action_date)}</td><td>{item.action_type}</td><td>{display(item.old_status)}</td><td>{display(item.new_status)}</td><td>{display(item.old_validity_months)}</td><td>{display(item.new_validity_months)}</td><td>{formatDate(item.old_renewal_date)}</td><td>{formatDate(item.new_renewal_date)}</td><td>{display(item.payment_amount)}</td><td>{display(item.amount_paid)}</td><td>{display(item.amount_pending)}</td><td>{display(item.payment_mode)}</td><td>{formatDate(item.payment_date)}</td><td>{display(item.transaction_id)}</td><td>{display(item.changed_by_name)}</td><td>{formatDateTime(item.undone_at)}</td><td>{display(item.undone_by_name)}</td><td>{display(item.undo_reason)}</td></tr>) : <tr><td colSpan="18">No history found.</td></tr>}</tbody></table></div><Pagination currentPage={historyPagination.page} totalItems={historyPagination.total} pageSize={historyPagination.page_size} onPageChange={(page) => setHistoryPagination((current) => ({ ...current, page }))} onPageSizeChange={(page_size) => setHistoryPagination((current) => ({ ...current, page: 1, page_size }))} itemName="history records" /></Modal>

    <Modal isOpen={modal === 'edit'} onClose={closeActionModal} title={`Renewal Action - ${selected?.username || ''}`} maxWidth="1100px" className="renewal-edit-modal" footer={<><button className="btn" type="button" onClick={closeActionModal}>Cancel</button><button className="btn btn-primary" type="button" disabled={saving} onClick={executeAction}>{saving ? 'Saving...' : 'Save Action'}</button></>}>
        {selected && <>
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
        {form.action === 'Reactivate SIM' ? <>
            <ModalSection title="Reactivation Details">
                <ModalGrid>
                    <Field label="Reactivation Date *"><DateInput className="form-control" required value={form.reactivation_date} onChange={(value) => setForm({ ...form, reactivation_date: value })} allowFuture /></Field>
                    <Field label="Previous Expiry Date"><input className="form-control" readOnly value={formatDate(selected?.next_renewal_date)} /></Field>
                    <Field label="Validity *"><select className="form-control" value={form.validity_months} onChange={(event) => setForm({ ...form, validity_months: event.target.value })}><option value="">Select validity</option>{validities.map((validity) => <option key={validity} value={validity}>{formatValidity(validity)}</option>)}</select></Field>
                    <Field label="Next Expiry / Renewal Date"><input className="form-control" readOnly value={formatDate(calculatedDate)} /></Field>
                    <Field label="Remarks"><input className="form-control" value={form.notes} onChange={(event) => setForm({ ...form, notes: event.target.value })} /></Field>
                </ModalGrid>
            </ModalSection>
            <ModalSection title="New Reactivation Payment">
                <ModalGrid>
                    <Field label="Reactivation Total Amount *"><input className="form-control" type="number" min="0.01" step="0.01" value={form.payment_amount} onChange={(event) => setForm({ ...form, payment_amount: event.target.value })} /></Field>
                    <Field label="Amount Paid *"><input className="form-control" type="number" min="0" step="0.01" value={form.amount_paid} onChange={(event) => setForm({ ...form, amount_paid: event.target.value })} /></Field>
                    <Field label="Pending Amount"><input className="form-control" readOnly value={pending.toFixed(2)} /></Field>
                    <Field label="Payment Status"><input className="form-control" readOnly value={paymentStatus} /></Field>
                    <Field label="Payment Mode"><select className="form-control" value={form.payment_mode} onChange={(event) => setForm({ ...form, payment_mode: event.target.value })}><option value="">Select mode</option>{PAYMENT_MODES.map((mode) => <option key={mode} value={mode}>{mode}</option>)}</select></Field>
                    <Field label="Payment Date"><DateInput className="form-control" value={form.payment_date} onChange={(value) => setForm({ ...form, payment_date: value })} allowFuture /></Field>
                    <Field label={`Transaction ID${Number(form.amount_paid) > 0 && form.payment_mode !== 'Cash' ? ' *' : ''}`}><input className="form-control" type="text" inputMode="numeric" maxLength={6} pattern="[0-9]{6}" value={form.transaction_id} onChange={(event) => setForm({ ...form, transaction_id: event.target.value.replace(/\D/g, '').slice(0, 6) })} /></Field>
                </ModalGrid>
            </ModalSection>
        </> : form.action === 'Renew SIM' ? <>
            <ModalSection title="Renewal Details">
                <ModalGrid>
                    <Field label="Renewal Due Date"><input className="form-control" readOnly value={formatDate(selected?.next_renewal_date)} /></Field>
                    <Field label="Validity *"><select className="form-control" value={form.validity_months} onChange={(event) => setForm({ ...form, validity_months: event.target.value })}><option value="">Select validity</option>{validities.map((validity) => <option key={validity} value={validity}>{formatValidity(validity)}</option>)}</select></Field>
                    <Field label="Next Renewal Date"><input className="form-control" readOnly value={formatDate(calculatedDate)} /></Field>
                </ModalGrid>
            </ModalSection>
            <ModalSection title="New Renewal Payment">
                <ModalGrid>
                    <Field label="Total Amount *"><input className="form-control" type="number" min="0.01" step="0.01" value={form.payment_amount} onChange={(event) => setForm({ ...form, payment_amount: event.target.value })} /></Field>
                    <Field label="Amount Paid *"><input className="form-control" type="number" min="0" step="0.01" value={form.amount_paid} onChange={(event) => setForm({ ...form, amount_paid: event.target.value })} /></Field>
                    <Field label="Pending Amount"><input className="form-control" readOnly value={pending.toFixed(2)} /></Field>
                    <Field label="Payment Status"><input className="form-control" readOnly value={paymentStatus} /></Field>
                    <Field label="Payment Mode"><select className="form-control" value={form.payment_mode} onChange={(event) => setForm({ ...form, payment_mode: event.target.value })}><option value="">Select mode</option>{PAYMENT_MODES.map((mode) => <option key={mode} value={mode}>{mode}</option>)}</select></Field>
                    <Field label="Payment Date"><DateInput className="form-control" value={form.payment_date} onChange={(value) => setForm({ ...form, payment_date: value })} allowFuture /></Field>
                    <Field label={`Transaction ID${Number(form.amount_paid) > 0 && form.payment_mode !== 'Cash' ? ' *' : ''}`}><input className="form-control" type="text" inputMode="numeric" maxLength={6} pattern="[0-9]{6}" value={form.transaction_id} onChange={(event) => setForm({ ...form, transaction_id: event.target.value.replace(/\D/g, '').slice(0, 6) })} /></Field>
                </ModalGrid>
            </ModalSection>
        </> : form.action === 'Safe Custody' ? (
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
                    <Field label={`Transaction ID${oldRenewalPayment.payment_mode !== 'Cash' ? ' *' : ''}`}><input className="form-control" type="text" inputMode="numeric" maxLength={6} pattern="[0-9]{6}" value={oldRenewalPayment.transaction_id} onChange={(event) => setOldRenewalPayment({ ...oldRenewalPayment, transaction_id: event.target.value.replace(/\D/g, '').slice(0, 6) })} /></Field>
                    <div style={{ display: 'flex', alignItems: 'flex-end' }}><button className="btn btn-primary" type="button" disabled={saving} onClick={recordOldRenewalPayment}>{saving ? 'Recording...' : 'Record Old Payment'}</button></div>
                </ModalGrid>}
            </ModalSection>
        )}
    </Modal>
    <Modal isOpen={modal === 'delete'} onClose={() => setModal(null)} title="Delete Renewal" maxWidth="460px" footer={<><button className="btn" type="button" onClick={() => setModal(null)}>Cancel</button><button className="btn btn-danger" type="button" disabled={saving} onClick={deleteRenewal}>{saving ? 'Deleting...' : 'Delete'}</button></>}><p>Are you sure you want to delete this renewal record?</p></Modal>
    <Modal isOpen={Boolean(undoTarget)} onClose={() => { if (!undoing) setUndoTarget(null); }} title="Undo Renewal" maxWidth="560px" footer={<><button className="btn" type="button" disabled={undoing} onClick={() => setUndoTarget(null)}>Cancel</button><button className="btn btn-danger" type="button" disabled={undoing || !undoReason.trim()} onClick={undoRenewal}>{undoing ? 'Undoing...' : 'Confirm Undo'}</button></>}>
        {undoTarget && <div>
            <p>This will restore the previous renewal state for this vehicle. Confirm only if this specific renewal transaction should be reversed.</p>
            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: 10, marginBottom: 16 }}>
                <div><strong>Customer</strong><div>{undoTarget.customer_record_id ? `Customer #${undoTarget.customer_record_id}` : '-'}</div></div>
                <div><strong>Username</strong><div>{display(undoTarget.username)}</div></div>
                <div><strong>Mobile</strong><div>{display(undoTarget.primary_mobile_no)}</div></div>
                <div><strong>Vehicle</strong><div>{display(undoTarget.vehicle_no)}</div></div>
                <div><strong>SIM</strong><div>{display(undoTarget.sim_no_1)}</div></div>
                <div><strong>Current renewal date</strong><div>{formatDate(undoTarget.next_renewal_date)}</div></div>
                <div><strong>Current validity</strong><div>{display(undoTarget.validity_months)} months</div></div>
            </div>
            <Field label="Reason for undo"><textarea className="form-control" rows="3" value={undoReason} onChange={(event) => setUndoReason(event.target.value)} maxLength={500} required /></Field>
        </div>}
    </Modal>
    <Modal isOpen={modal === 'confirm'} onClose={() => setModal('edit')} title={form.action}><p>{form.action === 'Deactivate SIM' ? 'Are you sure you want to deactivate this SIM?' : 'Move this SIM to Safe Custody without changing its saved expiry date?'}</p><div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8 }}><button className="btn" type="button" onClick={() => setModal('edit')}>Cancel</button><button className="btn btn-danger" type="button" disabled={saving} onClick={saveAction}>Confirm</button></div></Modal>
    </div>;
};

export default RenewalsPage;