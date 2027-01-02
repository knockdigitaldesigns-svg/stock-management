import { useCallback, useEffect, useState } from 'react';
import { Check, Eye, Search, ShieldCheck, X } from 'lucide-react';
import api from '../../services/api';
import Modal from '../../components/Modal/Modal';
import Pagination from '../../components/Pagination/Pagination';
import { formatDate, formatDateTime } from '../../utils/date';
import './RenewalActionVerificationPage.css';

const STATUSES = ['Pending Verification', 'Approved', 'Rejected'];
const HIDDEN_FIELDS = new Set([
    'renewal_id',
    'action_type',
    'approval_request_id',
    'payment_entries',
    'review_payment_entries',
    'renewal_details',
    'payment_details'
]);
const CURRENCY_FIELDS = new Set([
    'amount',
    'amount_paid',
    'amount_pending',
    'payment_amount',
    'original_transaction_amount',
    'original_amount',
    'allocated_amount',
    'already_allocated',
    'available_balance_now',
    'remaining_balance_after'
]);
const DATE_FIELDS = new Set([
    'action_date',
    'reactivation_date',
    'installation_date',
    'payment_date',
    'renewal_date',
    'old_next_renewal_date',
    'new_next_renewal_date',
    'old_renewal_date',
    'new_renewal_date',
    'old_installation_date',
    'new_installation_date'
]);
const TRANSACTION_TYPE_LABELS = new Map([
    ['shared_existing', 'Existing Shared Transaction'],
    ['shared_new', 'New Shared Transaction'],
    ['new', 'New Transaction'],
    ['none', 'Cash (No Transaction ID)']
]);

const labelFor = (key) => key
    .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
    .replaceAll('_', ' ')
    .replace(/\b\w/g, (letter) => letter.toUpperCase());

const formatValue = (value, key = '') => {
    if (value === null || value === undefined || value === '') return '—';
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    if (DATE_FIELDS.has(key)
        || (key.toLowerCase().includes('date') && typeof value === 'string')) {
        return formatDate(value);
    }
    if (key === 'transaction_type') {
        return TRANSACTION_TYPE_LABELS.get(value) || String(value);
    }
    if (CURRENCY_FIELDS.has(key) && Number.isFinite(Number(value))) {
        return Number(value).toLocaleString('en-IN', {
            style: 'currency',
            currency: 'INR',
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }
    if (typeof value === 'object') return '';
    return String(value);
};

function renderStructuredValue(value, key = '') {
    if (Array.isArray(value)) {
        if (!value.length) return <span>—</span>;
        return (
            <div className="renewal-verification-list">
                {value.map((item, index) => {
                    const transactionId = item && typeof item === 'object' ? item.transaction_id : '';
                    const transactionType = item && typeof item === 'object' ? item.transaction_type : '';
                    const title = transactionType
                        ? formatValue(transactionType, 'transaction_type')
                        : `${labelFor(key)} ${index + 1}`;
                    return (
                        <article className="renewal-verification-entry" key={`${key}-${transactionId || index}`}>
                            <h4>{title}{transactionId ? ` · ${transactionId}` : ''}</h4>
                            {item && typeof item === 'object'
                                ? renderStructuredFields(item)
                                : <span>{formatValue(item, key)}</span>}
                        </article>
                    );
                })}
            </div>
        );
    }
    if (value && typeof value === 'object') return renderStructuredFields(value);
    return <span>{formatValue(value, key)}</span>;
}

function renderStructuredFields(value) {
    const isTransactionEntry = Object.prototype.hasOwnProperty.call(value, 'transaction_type');
    const fields = Object.entries(value).filter(([key, fieldValue]) => (
        !HIDDEN_FIELDS.has(key)
        && !(isTransactionEntry && ['transaction_type', 'transaction_id'].includes(key))
        && fieldValue !== null
        && fieldValue !== ''
    ));
    if (!fields.length) return <span>—</span>;
    return (
        <div className="renewal-verification-object">
            {fields.map(([key, fieldValue]) => (
                <div className="renewal-verification-object-field" key={key}>
                    <strong>{labelFor(key)}</strong>
                    {renderStructuredValue(fieldValue, key)}
                </div>
            ))}
        </div>
    );
}

const RenewalActionVerificationPage = () => {
    const [status, setStatus] = useState(STATUSES[0]);
    const [search, setSearch] = useState('');
    const [requests, setRequests] = useState([]);
    const [pagination, setPagination] = useState({ total: 0, page: 1, page_size: 10, total_pages: 1 });
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [selected, setSelected] = useState(null);
    const [rejectReason, setRejectReason] = useState('');
    const [rejecting, setRejecting] = useState(false);
    const [canApprove, setCanApprove] = useState(false);
    const [canReject, setCanReject] = useState(false);
    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');

    const loadQueue = useCallback(async () => {
        try {
            setLoading(true);
            setError('');
            const response = await api.get('/renewals/verification_list.php', {
                params: { status, search: search.trim(), page, page_size: pageSize }
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Failed to load renewal verification requests.');
            }
            const data = response.data.data || {};
            setRequests(data.requests || []);
            setPagination(data.pagination || { total: 0, page, page_size: pageSize, total_pages: 1 });
            setCanApprove(Boolean(data.can_approve));
            setCanReject(Boolean(data.can_reject));
        } catch (loadError) {
            setError(loadError.response?.data?.message || loadError.message || 'Failed to load renewal verification requests.');
        } finally {
            setLoading(false);
        }
    }, [status, search, page, pageSize]);

    useEffect(() => {
        loadQueue();
    }, [loadQueue]);

    const updateStatus = (nextStatus) => {
        setStatus(nextStatus);
        setPage(1);
        setSelected(null);
    };

    const decide = async (action) => {
        if (!selected || saving || (action === 'approve' ? !canApprove : !canReject)) return;
        if (action === 'reject' && !rejectReason.trim()) {
            setError('Enter a reason before rejecting this request.');
            return;
        }
        try {
            setSaving(true);
            setError('');
            setNotice('');
            if (action === 'approve') {
                const endpoint = selected.request_type === 'undo'
                    ? '/renewals/undo.php'
                    : '/renewals/action.php';
                const response = await api.post(endpoint, { approval_request_id: Number(selected.id) });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to approve renewal request.');
                }
                setNotice(response.data.message || 'Renewal request approved and applied.');
            } else {
                const response = await api.post('/renewals/verification_decide.php', {
                    request_id: Number(selected.id),
                    action: 'reject',
                    reason: rejectReason.trim()
                });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to reject renewal request.');
                }
                setNotice(response.data.message || 'Renewal request rejected.');
            }
            setSelected(null);
            setRejecting(false);
            setRejectReason('');
            await loadQueue();
        } catch (decisionError) {
            setError(decisionError.response?.data?.message || decisionError.message || 'Unable to complete verification decision.');
        } finally {
            setSaving(false);
        }
    };

    const requestPayload = selected?.payload || {};
    const paymentEntries = requestPayload.review_payment_entries || requestPayload.payment_entries || [];

    return (
        <div className="page-container verification-page renewal-verification-page">
            <div className="page-header">
                <div>
                    <h1><ShieldCheck size={22} /> Renewal Action Verification</h1>
                    <p>Review and approve renewal changes before they are applied.</p>
                </div>
            </div>

            {error && <div className="alert alert-danger" role="alert">{error}</div>}
            {notice && <div className="alert alert-success" role="status">{notice}</div>}

            <div className="verification-tabs" role="tablist" aria-label="Renewal verification status">
                {STATUSES.map((item) => (
                    <button
                        key={item}
                        type="button"
                        role="tab"
                        aria-selected={status === item}
                        className={`verification-tab ${status === item ? 'active' : ''}`}
                        onClick={() => updateStatus(item)}
                    >
                        {item}
                    </button>
                ))}
            </div>

            <div className="verification-toolbar">
                <label className="verification-search">
                    <Search size={16} />
                    <input
                        type="search"
                        className="form-control"
                        value={search}
                        onChange={(event) => {
                            setSearch(event.target.value);
                            setPage(1);
                        }}
                        placeholder="Search customer, vehicle, action, or submitter"
                    />
                </label>
                <button type="button" className="btn btn-secondary" onClick={loadQueue} disabled={loading}>
                    {loading ? 'Loading...' : 'Refresh'}
                </button>
            </div>

            <div className="verification-table-card">
                <div className="table-responsive">
                    <table className="data-table verification-table">
                        <thead>
                            <tr>
                                <th>Action</th>
                                <th>Customer</th>
                                <th>Vehicle</th>
                                <th>Current SIM Status</th>
                                <th>Submitted By</th>
                                <th>Submitted At</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan="8">Loading verification requests...</td></tr>
                            ) : requests.length === 0 ? (
                                <tr><td colSpan="8">No renewal verification requests found.</td></tr>
                            ) : requests.map((request) => (
                                <tr key={request.id}>
                                    <td>{request.action_type || 'Edit Renewal'}</td>
                                    <td>{request.customer_name || '—'}</td>
                                    <td>{request.vehicle_no || '—'}</td>
                                    <td>{request.current_sim_status || '—'}</td>
                                    <td>{request.submitted_by || '—'}</td>
                                    <td>{formatDateTime(request.submitted_at)}</td>
                                    <td>{request.status}</td>
                                    <td>
                                        <button
                                            type="button"
                                            className="btn btn-secondary"
                                            onClick={() => {
                                                setSelected(request);
                                                setRejecting(false);
                                                setRejectReason('');
                                            }}
                                        >
                                            <Eye size={16} /> View
                                        </button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            <Pagination
                currentPage={pagination.page || page}
                totalItems={pagination.total}
                pageSize={pagination.page_size || pageSize}
                onPageChange={setPage}
                onPageSizeChange={(nextPageSize) => {
                    setPage(1);
                    setPageSize(nextPageSize);
                }}
                itemName="verification requests"
            />

            <Modal
                isOpen={Boolean(selected)}
                onClose={() => {
                    if (!saving) {
                        setSelected(null);
                        setRejecting(false);
                        setRejectReason('');
                    }
                }}
                title={`Renewal Request #${selected?.id || ''}`}
                maxWidth="850px"
                footer={selected && (
                    <div className="renewal-verification-footer">
                        {canReject && selected.can_reject && selected.status === 'Pending Verification' && !rejecting && (
                            <>
                                <button type="button" className="btn btn-danger" disabled={saving} onClick={() => setRejecting(true)}>
                                    <X size={16} /> Reject
                                </button>
                            </>
                        )}
                        {canApprove && selected.can_approve && selected.status === 'Pending Verification' && !rejecting && (
                            <>
                                <button type="button" className="btn btn-primary" disabled={saving} onClick={() => decide('approve')}>
                                    <Check size={16} /> {saving ? 'Applying...' : 'Approve & Apply'}
                                </button>
                            </>
                        )}
                        {canReject && selected.can_reject && selected.status === 'Pending Verification' && rejecting && (
                            <>
                                <button type="button" className="btn" disabled={saving} onClick={() => setRejecting(false)}>Cancel</button>
                                <button type="button" className="btn btn-danger" disabled={saving} onClick={() => decide('reject')}>
                                    {saving ? 'Rejecting...' : 'Confirm Rejection'}
                                </button>
                            </>
                        )}
                    </div>
                )}
            >
                {selected && (
                    <>
                        <div className="renewal-verification-summary">
                            <div><strong>Customer</strong><span>{selected.customer_name || '—'}</span></div>
                            <div><strong>Vehicle</strong><span>{selected.vehicle_no || '—'}</span></div>
                            <div><strong>SIM No</strong><span>{selected.current_sim_no || '—'}</span></div>
                            <div><strong>IMEI No</strong><span>{selected.current_imei_no || '—'}</span></div>
                            <div><strong>Current SIM Status</strong><span>{selected.current_sim_status || '—'}</span></div>
                            <div><strong>Current Validity</strong><span>{selected.current_validity_months ? `${selected.current_validity_months} months` : '—'}</span></div>
                            <div><strong>Current Installation Date</strong><span>{selected.current_installation_date ? formatDate(selected.current_installation_date) : '—'}</span></div>
                            <div><strong>Current Next Renewal Date</strong><span>{selected.current_next_renewal_date ? formatDate(selected.current_next_renewal_date) : '—'}</span></div>
                            <div><strong>Action</strong><span>{selected.action_type || 'Edit Renewal'}</span></div>
                            <div><strong>Submitted By</strong><span>{selected.submitted_by || '—'}</span></div>
                            <div><strong>Submitted At</strong><span>{formatDateTime(selected.submitted_at)}</span></div>
                            <div><strong>Status</strong><span>{selected.status}</span></div>
                            {selected.rejection_reason && <div><strong>Rejection Reason</strong><span>{selected.rejection_reason}</span></div>}
                        </div>
                        {requestPayload.renewal_details && (
                            <>
                                <h3 className="renewal-verification-section-title">Renewal Details</h3>
                                {renderStructuredValue(requestPayload.renewal_details, 'renewal_details')}
                            </>
                        )}
                        {requestPayload.payment_details && (
                            <>
                                <h3 className="renewal-verification-section-title">Payment Details</h3>
                                {renderStructuredValue(requestPayload.payment_details, 'payment_details')}
                            </>
                        )}
                        {paymentEntries.length > 0 && (
                            <>
                                <h3 className="renewal-verification-section-title">Payment Entries</h3>
                                {renderStructuredValue(paymentEntries, 'payment_entries')}
                            </>
                        )}
                        {rejecting && (
                            <label className="form-group renewal-verification-reason">
                                <span className="form-label">Rejection reason *</span>
                                <textarea
                                    className="form-control"
                                    rows={3}
                                    maxLength={500}
                                    value={rejectReason}
                                    onChange={(event) => setRejectReason(event.target.value)}
                                />
                            </label>
                        )}
                    </>
                )}
            </Modal>
        </div>
    );
};

export default RenewalActionVerificationPage;
