import { useEffect, useState } from 'react';
import { Eye, Pencil, Plus, RotateCcw, Search, Trash2 } from 'lucide-react';
import api from '../../services/api';
import Modal from '../../components/Modal/Modal';
import Pagination from '../../components/Pagination/Pagination';
import usePagination from '../../hooks/usePagination';
import RecordViewModal from '../../components/RecordViewModal/RecordViewModal';
import { useAuth } from '../../context/AuthContext';
import { showGlobalError } from '../../context/ErrorContext';
import { formatDate } from '../../utils/date';
import { refreshPaymentModes } from '../../constants/paymentModes';

const PaymentModesPage = () => {
    const { hasPermission } = useAuth();
    const [paymentModes, setPaymentModes] = useState([]);
    const [loading, setLoading] = useState(true);
    const [showModal, setShowModal] = useState(false);
    const [editingMode, setEditingMode] = useState(null);
    const [viewingMode, setViewingMode] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('');
    const [modeName, setModeName] = useState('');
    const [status, setStatus] = useState('Active');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');

    const fetchPaymentModes = async () => {
        try {
            const response = await api.get('/payment_modes/list.php');
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to load payment modes.');
            }
            setPaymentModes(response.data.data?.payment_modes || []);
        } catch (requestError) {
            setError(requestError.response?.data?.message || requestError.message || 'Unable to load payment modes.');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        let active = true;
        const loadPaymentModes = async () => {
            try {
                const response = await api.get('/payment_modes/list.php');
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to load payment modes.');
                }
                if (active) setPaymentModes(response.data.data?.payment_modes || []);
            } catch (requestError) {
                if (active) {
                    setError(requestError.response?.data?.message || requestError.message || 'Unable to load payment modes.');
                }
            } finally {
                if (active) setLoading(false);
            }
        };
        loadPaymentModes();
        return () => {
            active = false;
        };
    }, []);

    const openModal = (paymentMode = null) => {
        setShowModal(true);
        setEditingMode(paymentMode);
        setModeName(paymentMode?.mode_name || '');
        setStatus(paymentMode?.status || 'Active');
        setError('');
        setMessage('');
    };

    const closeModal = () => {
        if (saving) return;
        setShowModal(false);
        setEditingMode(null);
        setModeName('');
        setStatus('Active');
        setError('');
    };

    const save = async () => {
        const name = modeName.trim();
        if (!name) {
            setError('Payment mode name is required.');
            showGlobalError('Payment mode name is required.');
            return;
        }
        if (name.length > 50) {
            setError('Payment mode name cannot exceed 50 characters.');
            showGlobalError('Payment mode name cannot exceed 50 characters.');
            return;
        }

        setSaving(true);
        setError('');
        try {
            const response = await api.post(
                editingMode ? '/payment_modes/update.php' : '/payment_modes/create.php',
                editingMode
                    ? { id: editingMode.id, mode_name: name, status }
                    : { mode_name: name, status }
            );
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to save payment mode.');
            }
            await refreshPaymentModes();
            setShowModal(false);
            setEditingMode(null);
            setModeName('');
            setStatus('Active');
            setMessage(response.data.message || 'Payment mode saved successfully.');
            await fetchPaymentModes();
        } catch (requestError) {
            const errorMessage = requestError.response?.data?.message || requestError.message || 'Unable to save payment mode.';
            setError(errorMessage);
            showGlobalError(errorMessage);
        } finally {
            setSaving(false);
        }
    };

    const filteredModes = paymentModes.filter((paymentMode) => {
        const matchesSearch = String(paymentMode.mode_name || '')
            .toLowerCase()
            .includes(search.trim().toLowerCase());
        const matchesStatus = !statusFilter || paymentMode.status === statusFilter;
        return matchesSearch && matchesStatus;
    });
    const {
        page,
        setPage,
        pageSize,
        setPageSize,
        totalItems,
        paginatedItems
    } = usePagination(filteredModes, 10, [search, statusFilter]);

    const resetFilters = () => {
        setSearch('');
        setStatusFilter('');
        setPage(1);
    };

    const removePaymentMode = async () => {
        if (!deleteTarget) return;
        try {
            const response = await api.post('/payment_modes/delete.php', { id: deleteTarget.id });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to delete payment mode.');
            }
            setDeleteTarget(null);
            setMessage(response.data.message || 'Payment mode deleted successfully.');
            await fetchPaymentModes();
            await refreshPaymentModes();
        } catch (requestError) {
            const errorMessage = requestError.response?.data?.message || requestError.message || 'Unable to delete payment mode.';
            setError(errorMessage);
            showGlobalError(errorMessage);
        }
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Payment Modes</h2>
                    <p className="page-subtitle">Manage the payment modes available in payment dropdowns.</p>
                </div>
                {hasPermission('payment_modes.add') && (
                    <div className="header-actions">
                        <button className="btn btn-primary" type="button" onClick={() => openModal()}>
                            <Plus size={16} /> Add Payment Mode
                        </button>
                    </div>
                )}
            </div>

            {message && <div className="alert alert-success">{message}</div>}
            {error && !showModal && <div className="alert alert-danger">{error}</div>}

            <div className="card">
                <div className="table-filter-card card" style={{ padding: '20px 22px', marginBottom: '20px' }}>
                    <div className="table-filter-grid">
                        <div className="filter-group">
                            <label className="filter-label">Search</label>
                            <div className="search-input-wrapper">
                                <Search size={16} className="search-icon" />
                                <input
                                    type="text"
                                    placeholder="Search payment mode..."
                                    value={search}
                                    onChange={(event) => {
                                        setSearch(event.target.value);
                                        setPage(1);
                                    }}
                                    className="form-control filter-input has-icon table-filter-search"
                                />
                            </div>
                        </div>
                        <div className="filter-group">
                            <label className="filter-label">Status</label>
                            <select
                                value={statusFilter}
                                onChange={(event) => {
                                    setStatusFilter(event.target.value);
                                    setPage(1);
                                }}
                                className="form-control filter-input"
                            >
                                <option value="">All Statuses</option>
                                <option value="Active">Active</option>
                                <option value="Inactive">Inactive</option>
                            </select>
                        </div>
                    </div>
                    <div className="table-filter-actions">
                        <button type="button" className="btn btn-primary table-filter-btn" onClick={() => setPage(1)}>
                            <Search size={16} /> Search
                        </button>
                        <button type="button" className="btn btn-secondary table-filter-btn" onClick={resetFilters}>
                            <RotateCcw size={16} /> Reset
                        </button>
                    </div>
                </div>
                <div className="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>Payment Mode</th>
                                <th>Status</th>
                                <th>Created Date</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan="4" className="text-center">Loading payment modes...</td></tr>
                            ) : paginatedItems.length === 0 ? (
                                <tr><td colSpan="4" className="text-center empty-state">No payment modes found.</td></tr>
                            ) : paginatedItems.map((paymentMode) => (
                                <tr key={paymentMode.id}>
                                    <td title={paymentMode.mode_name} style={{ fontWeight: 500 }}>{paymentMode.mode_name}</td>
                                    <td>
                                        <span className={`badge ${paymentMode.status === 'Active' ? 'badge-success' : 'badge-danger'}`}>
                                            {paymentMode.status}
                                        </span>
                                    </td>
                                    <td>{formatDate(paymentMode.created_at)}</td>
                                    <td>
                                        <div className="action-buttons">
                                            {hasPermission('payment_modes.view') && (
                                                <button
                                                    type="button"
                                                    className="icon-btn view"
                                                    title="View"
                                                    aria-label={`View ${paymentMode.mode_name}`}
                                                    onClick={() => setViewingMode(paymentMode)}
                                                >
                                                    <Eye size={16} />
                                                </button>
                                            )}
                                            {hasPermission('payment_modes.edit') && (
                                                <button
                                                    type="button"
                                                    className="icon-btn edit"
                                                    title="Edit"
                                                    aria-label={`Edit ${paymentMode.mode_name}`}
                                                    onClick={() => openModal(paymentMode)}
                                                >
                                                    <Pencil size={16} />
                                                </button>
                                            )}
                                            {hasPermission('payment_modes.delete') && (
                                                <button
                                                    type="button"
                                                    className="icon-btn delete"
                                                    title="Delete"
                                                    aria-label={`Delete ${paymentMode.mode_name}`}
                                                    onClick={() => setDeleteTarget(paymentMode)}
                                                >
                                                    <Trash2 size={16} />
                                                </button>
                                            )}
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pagination
                    currentPage={page}
                    totalItems={totalItems}
                    pageSize={pageSize}
                    onPageChange={setPage}
                    onPageSizeChange={setPageSize}
                    itemName="payment modes"
                />
            </div>

            {showModal && (
                <Modal
                    isOpen
                    title={editingMode ? 'Edit Payment Mode' : 'Add Payment Mode'}
                    onClose={closeModal}
                    maxWidth="480px"
                    footer={(
                        <>
                            <button className="btn btn-outline" type="button" onClick={closeModal} disabled={saving}>Cancel</button>
                            <button className="btn btn-primary" type="button" onClick={save} disabled={saving}>
                                {saving ? 'Saving...' : editingMode ? 'Update Payment Mode' : 'Save Payment Mode'}
                            </button>
                        </>
                    )}
                >
                    <div className="form-group">
                        <label className="form-label">Payment Mode Name *</label>
                        <input
                            className="form-control"
                            type="text"
                            maxLength={50}
                            value={modeName}
                            onChange={(event) => setModeName(event.target.value)}
                            placeholder="Enter payment mode"
                            autoFocus
                        />
                        <label className="form-label">Status *</label>
                        <select
                            className="form-control"
                            value={status}
                            onChange={(event) => setStatus(event.target.value)}
                        >
                            <option value="Active">Active</option>
                            <option value="Inactive">Inactive</option>
                        </select>
                        {error && <div className="text-danger">{error}</div>}
                    </div>
                </Modal>
            )}
            {deleteTarget && (
                <Modal
                    isOpen
                    title="Delete Payment Mode"
                    onClose={() => setDeleteTarget(null)}
                    maxWidth="420px"
                    footer={(
                        <>
                            <button type="button" className="btn btn-outline" onClick={() => setDeleteTarget(null)}>Cancel</button>
                            <button type="button" className="btn btn-danger" onClick={removePaymentMode}>Delete</button>
                        </>
                    )}
                >
                    <p>Are you sure you want to delete this payment mode?</p>
                </Modal>
            )}
            {viewingMode && (
                <RecordViewModal
                    isOpen
                    onClose={() => setViewingMode(null)}
                    title="Payment Mode Details"
                    record={viewingMode}
                    fields={[
                        { label: 'Payment Mode', key: 'mode_name' },
                        { label: 'Status', key: 'status' },
                        { label: 'Created Date', key: 'created_at', format: (value) => formatDate(value) }
                    ]}
                />
            )}
        </div>
    );
};

export default PaymentModesPage;
