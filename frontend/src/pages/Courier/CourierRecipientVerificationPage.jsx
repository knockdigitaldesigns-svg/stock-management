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
            setLoading(true);
            await loadRequests();
        } catch (error) {
            showGlobalError(error.response?.data?.message || error.message || 'Unable to update recipient verification.');
        } finally {
            setProcessing(false);
        }
    };

    return (
        <div className="page-container courier-recipient-verification">
            <div className="page-header">
                <div>
                    <h2><ShieldCheck size={24} /> Dealer &amp; Technician Verification</h2>
                    <p className="page-subtitle">Review couriered devices and SIMs after delivery. Approved assets are allocated to the recipient.</p>
                </div>
                <button
                    type="button"
                    className="btn btn-outline"
                    onClick={() => {
                        setLoading(true);
                        loadRequests();
                    }}
                    disabled={loading}
                >
                    <RefreshCw size={16} /> Refresh
                </button>
            </div>

            {notice && <div className="alert alert-success" role="status">{notice}</div>}

            <div className="card courier-recipient-verification-card">
                <div className="courier-recipient-verification-table-wrap">
                    <table className="courier-recipient-verification-table">
                        <thead>
                            <tr>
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
                                <tr><td colSpan="8" className="courier-recipient-empty">Loading verification requests...</td></tr>
                            ) : requests.length === 0 ? (
                                <tr><td colSpan="8" className="courier-recipient-empty">No reached dealer or technician couriers are awaiting verification.</td></tr>
                            ) : requests.map((request) => (
                                <tr key={request.id}>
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
                                                disabled={processing}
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
                            setPage(nextPage);
                        }}
                        onPageSizeChange={(nextPageSize) => {
                            setLoading(true);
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
        </div>
    );
};

export default CourierRecipientVerificationPage;
