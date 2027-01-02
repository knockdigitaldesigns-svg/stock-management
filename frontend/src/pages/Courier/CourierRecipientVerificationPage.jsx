import { useCallback, useEffect, useState } from 'react';
import { CheckCircle, RefreshCw, ShieldCheck, XCircle } from 'lucide-react';
import api from '../../services/api';
import Pagination from '../../components/Pagination/Pagination';
import Modal from '../../components/Modal/Modal';
import { showGlobalError } from '../../context/ErrorContext';
import { formatDate } from '../../utils/date';
import './CourierRecipientVerificationPage.css';

const fetchRecipientVerifications = async (page, pageSize) => {
    const response = await api.get('/courier/recipient_verification_list.php', {
        params: { page, page_size: pageSize },
        skipGlobalError: true
    });
    if (!response.data?.success) {
        throw new Error(response.data?.message || 'Unable to load recipient verifications.');
    }
    return response.data.data || {};
};

const CourierRecipientVerificationPage = () => {
    const [requests, setRequests] = useState([]);
    const [pagination, setPagination] = useState({ total: 0, page: 1, page_size: 10, total_pages: 1 });
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [loading, setLoading] = useState(true);
    const [processing, setProcessing] = useState(false);
    const [notice, setNotice] = useState('');
    const [actionTarget, setActionTarget] = useState(null);
    const [selectedIds, setSelectedIds] = useState([]);
    const [bulkConfirmOpen, setBulkConfirmOpen] = useState(false);
    const [bulkFailures, setBulkFailures] = useState([]);

    const loadRequests = useCallback(async () => {
        try {
            const data = await fetchRecipientVerifications(page, pageSize);
            const nextPagination = data.pagination
                || { total: 0, page, page_size: pageSize, total_pages: 1 };
            if (page > nextPagination.total_pages) {
                setPage(nextPagination.total_pages);
                return;
            }
            setRequests(Array.isArray(data.requests) ? data.requests : []);
            setPagination(nextPagination);
        } catch (error) {
            showGlobalError(error.response?.data?.message || error.message || 'Unable to load recipient verifications.');
        } finally {
            setLoading(false);
        }
    }, [page, pageSize]);

    useEffect(() => {
        let active = true;
        fetchRecipientVerifications(page, pageSize)
            .then((data) => {
                if (!active) return;
                const nextPagination = data.pagination
                    || { total: 0, page, page_size: pageSize, total_pages: 1 };
                if (page > nextPagination.total_pages) {
                    setPage(nextPagination.total_pages);
                    return;
                }
                setRequests(Array.isArray(data.requests) ? data.requests : []);
                setPagination(nextPagination);
            })
            .catch((error) => {
                if (active) {
                    showGlobalError(error.response?.data?.message || error.message || 'Unable to load recipient verifications.');
                }
            })
            .finally(() => {
                if (active) setLoading(false);
            });
        return () => {
            active = false;
        };
    }, [page, pageSize]);

    const handleAction = async () => {
        if (!actionTarget || processing) return;
        setProcessing(true);
        setNotice('');
        try {
            const response = await api.post('/courier/approve.php', {
                id: Number(actionTarget.request.id),
                recipient_verification_action: actionTarget.action
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to update recipient verification.');
            }
            setNotice(response.data.message || 'Recipient verification updated.');
            setActionTarget(null);
            setSelectedIds((ids) => ids.filter((id) => id !== Number(actionTarget.request.id)));
            setLoading(true);
            await loadRequests();
        } catch (error) {
            showGlobalError(error.response?.data?.message || error.message || 'Unable to update recipient verification.');
        } finally {
            setProcessing(false);
        }
    };

    const handleBulkApprove = async () => {
        if (selectedIds.length === 0 || processing) return;
        const selectedRequests = requests.filter((request) => selectedIds.includes(Number(request.id)));
        setProcessing(true);
        setBulkConfirmOpen(false);
        setNotice('');
        setBulkFailures([]);
        const approved = [];
        const failed = [];
        try {
            for (const id of selectedIds) {
                const request = selectedRequests.find((item) => Number(item.id) === id);
                try {
                    const response = await api.post('/courier/approve.php', {
                        id,
                        recipient_verification_action: 'approve'
                    }, { skipGlobalError: true });
                    if (!response.data?.success) {
                        throw new Error(response.data?.message || 'Unable to approve recipient verification.');
                    }
                    approved.push(id);
                } catch (error) {
                    failed.push({
                        id,
                        requestCode: request?.request_code || `CR-${id}`,
                        message: error.response?.data?.message || error.message || 'Approval failed.'
                    });
                }
            }
            setNotice(`Bulk approval complete: ${approved.length} approved, ${failed.length} failed.`);
            setBulkFailures(failed);
            setSelectedIds([]);
            setLoading(true);
            await loadRequests();
        } finally {
            setProcessing(false);
        }
    };

    const toggleSelectAllOnPage = (checked) => {
        const pageIds = requests.map((request) => Number(request.id));
        setSelectedIds((current) => checked
            ? Array.from(new Set([...current, ...pageIds]))
            : current.filter((id) => !pageIds.includes(id)));
    };
    const selectedRequests = requests.filter((request) => selectedIds.includes(Number(request.id)));

    return (
        <div className="page-container courier-recipient-verification">
            <div className="page-header">
                <div>
                    <h2><ShieldCheck size={24} /> Dealer &amp; Technician Verification</h2>
                    <p className="page-subtitle">Review couriered devices and SIMs after delivery. Approved assets are allocated to the recipient.</p>
                </div>
                <div className="courier-recipient-header-actions">
                    <button
                        type="button"
                        className="btn btn-success"
                        onClick={() => setBulkConfirmOpen(true)}
                        disabled={processing || selectedIds.length === 0}
                    >
                        <CheckCircle size={16} /> Bulk Approve ({selectedIds.length})
                    </button>
                    <button
                        type="button"
                        className="btn btn-outline"
                        onClick={() => {
                            setLoading(true);
                            loadRequests();
                        }}
                        disabled={loading || processing}
                    >
                        <RefreshCw size={16} /> Refresh
                    </button>
                </div>
            </div>

            {notice && <div className={`alert ${bulkFailures.length > 0 ? 'alert-warning' : 'alert-success'}`} role="status">{notice}</div>}
            {bulkFailures.length > 0 && (
                <div className="alert alert-warning" role="alert">
                    <strong>Could not approve:</strong>
                    <ul>
                        {bulkFailures.map((failure) => (
                            <li key={failure.id}>{failure.requestCode}: {failure.message}</li>
                        ))}
                    </ul>
                </div>
            )}

            <div className="card courier-recipient-verification-card">
                <div className="courier-recipient-verification-table-wrap">
                    <table className="courier-recipient-verification-table">
                        <thead>
                            <tr>
                                <th>
                                    <input
                                        type="checkbox"
                                        aria-label="Select all verification requests on this page"
                                        checked={requests.length > 0 && requests.every((request) => selectedIds.includes(Number(request.id)))}
                                        onChange={(event) => toggleSelectAllOnPage(event.target.checked)}
                                        disabled={processing || requests.length === 0}
                                    />
                                </th>
                                <th>Courier Request</th>
                                <th>Recipient</th>
                                <th>Device Model</th>
                                <th>Device IMEI</th>
                                <th>SIM Type</th>
                                <th>SIM Number</th>
                                <th>Courier / Tracking</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan="9" className="courier-recipient-empty">Loading verification requests...</td></tr>
                            ) : requests.length === 0 ? (
                                <tr><td colSpan="9" className="courier-recipient-empty">No reached dealer or technician couriers are awaiting verification.</td></tr>
                            ) : requests.map((request) => (
                                <tr key={request.id}>
                                    <td>
                                        <input
                                            type="checkbox"
                                            aria-label={`Select ${request.request_code || `CR-${request.id}`}`}
                                            checked={selectedIds.includes(Number(request.id))}
                                            onChange={() => setSelectedIds((ids) => ids.includes(Number(request.id))
                                                ? ids.filter((id) => id !== Number(request.id))
                                                : [...ids, Number(request.id)])}
                                            disabled={processing}
                                        />
                                    </td>
                                    <td>
                                        <strong>{request.request_code || `CR-${request.id}`}</strong>
                                        <small>{request.courier_date ? formatDate(request.courier_date) : '-'}</small>
                                    </td>
                                    <td>
                                        <strong>{request.recipient_name || '-'}</strong>
                                        <small>{request.courier_to_person || '-'}</small>
                                    </td>
                                    <td>{request.device_model || '-'}</td>
                                    <td className="courier-recipient-code">{request.imei_no || '-'}</td>
                                    <td>{request.sim_type || '-'}</td>
                                    <td className="courier-recipient-code">{request.sim_no || '-'}</td>
                                    <td>
                                        <strong>{request.courier_send_via || '-'}</strong>
                                        <small>{request.tracking_id || 'No tracking ID'}</small>
                                    </td>
                                    <td>
                                        <div className="courier-recipient-actions">
                                            <button
                                                type="button"
                                                className="btn btn-success"
                                                onClick={() => setActionTarget({ request, action: 'approve' })}
                                                disabled={processing || selectedIds.includes(Number(request.id))}
                                            >
                                                <CheckCircle size={16} /> Approve
                                            </button>
                                            <button
                                                type="button"
                                                className="btn btn-danger"
                                                onClick={() => setActionTarget({ request, action: 'reject' })}
                                                disabled={processing}
                                            >
                                                <XCircle size={16} /> Reject
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                {requests.length > 0 && (
                    <Pagination
                        currentPage={page}
                        pageSize={pageSize}
                        totalItems={pagination.total}
                        onPageChange={(nextPage) => {
                            setLoading(true);
                            setSelectedIds([]);
                            setPage(nextPage);
                        }}
                        onPageSizeChange={(nextPageSize) => {
                            setLoading(true);
                            setSelectedIds([]);
                            setPage(1);
                            setPageSize(nextPageSize);
                        }}
                        itemName="verification requests"
                    />
                )}
            </div>

            {actionTarget && (
                <Modal
                    isOpen={Boolean(actionTarget)}
                    onClose={() => !processing && setActionTarget(null)}
                    title={actionTarget.action === 'approve' ? 'Approve Recipient Verification' : 'Reject Recipient Verification'}
                >
                    <div className="courier-recipient-confirm">
                        <p>
                            {actionTarget.action === 'approve'
                                ? `Approve the delivered assets for ${actionTarget.request.recipient_name || actionTarget.request.courier_to_person}? This will allocate the listed device/SIM to them.`
                                : `Reject the delivered assets for ${actionTarget.request.recipient_name || actionTarget.request.courier_to_person}? This will not allocate them and will release them to available stock.`}
                        </p>
                        <div className="courier-recipient-confirm-assets">
                            <span><strong>Device:</strong> {actionTarget.request.device_model || '-'} / {actionTarget.request.imei_no || '-'}</span>
                            <span><strong>SIM:</strong> {actionTarget.request.sim_type || '-'} / {actionTarget.request.sim_no || '-'}</span>
                        </div>
                        <div className="courier-recipient-confirm-actions">
                            <button type="button" className="btn btn-outline" onClick={() => setActionTarget(null)} disabled={processing}>Cancel</button>
                            <button
                                type="button"
                                className={`btn ${actionTarget.action === 'approve' ? 'btn-success' : 'btn-danger'}`}
                                onClick={handleAction}
                                disabled={processing}
                            >
                                {processing ? 'Saving...' : actionTarget.action === 'approve' ? 'Confirm Approve' : 'Confirm Reject'}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}
            {bulkConfirmOpen && (
                <Modal
                    isOpen
                    onClose={() => !processing && setBulkConfirmOpen(false)}
                    title="Bulk Approve Recipient Verifications"
                    maxWidth="520px"
                    footer={(
                        <div className="courier-recipient-confirm-actions">
                            <button type="button" className="btn btn-outline" onClick={() => setBulkConfirmOpen(false)} disabled={processing}>Cancel</button>
                            <button type="button" className="btn btn-success" onClick={handleBulkApprove} disabled={processing || selectedIds.length === 0}>
                                {processing ? 'Approving...' : `Approve ${selectedIds.length} Selected`}
                            </button>
                        </div>
                    )}
                >
                    <div className="courier-recipient-confirm">
                        <p>Approve the delivered assets for these {selectedIds.length} dealer/technician verification requests?</p>
                        <div className="courier-recipient-confirm-assets">
                            {selectedRequests.map((request) => (
                                <span key={request.id}>
                                    <strong>{request.request_code || `CR-${request.id}`} · {request.recipient_name || request.courier_to_person}</strong>
                                    {' — '}{request.device_model || 'No device'} / {request.imei_no || '-'}
                                    {' · '}{request.sim_type || 'No SIM'} / {request.sim_no || '-'}
                                </span>
                            ))}
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
};

export default CourierRecipientVerificationPage;
