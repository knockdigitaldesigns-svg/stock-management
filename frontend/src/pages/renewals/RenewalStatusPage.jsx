import { useCallback, useEffect, useState } from 'react';
import { Pencil, Plus, Power } from 'lucide-react';
import api from '../../services/api';
import Modal from '../../components/Modal/Modal';
import Pagination from '../../components/Pagination/Pagination';
import TableFilterBar, { emptyTableFilters } from '../../components/TableFilterBar/TableFilterBar';
import { useConfirmation } from '../../components/Modal/useConfirmation';
import { useAuth } from '../../context/AuthContext';
import { formatDate } from '../../utils/date';
import './RenewalStatusPage.css';

const initialForm = {
    status_name: '',
    status_type: 'Open',
    color: '#6c757d',
    display_order: '0'
};
const statusTypes = ['Open', 'Active', 'Resolved', 'Lost'];

const RenewalStatusPage = () => {
    const { hasPermission } = useAuth();
    const canAdd = hasPermission('renewal_followup_statuses.add');
    const canEdit = hasPermission('renewal_followup_statuses.edit');
    const canActivate = hasPermission('renewal_followup_statuses.activate');
    const { confirm, confirmationDialog } = useConfirmation();
    const [statuses, setStatuses] = useState([]);
    const [filters, setFilters] = useState(emptyTableFilters);
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [total, setTotal] = useState(0);
    const [form, setForm] = useState(initialForm);
    const [editingStatus, setEditingStatus] = useState(null);
    const [modalOpen, setModalOpen] = useState(false);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');

    const loadStatuses = useCallback(async () => {
        try {
            const response = await api.get('/renewal_followups/statuses.php', {
                params: {
                    page,
                    page_size: pageSize,
                    search: filters.search,
                    status: filters.status
                }
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to load renewal statuses.');
            }
            setError('');
            const data = response.data.data || {};
            setStatuses(data.statuses || []);
            setTotal(Number(data.pagination?.total || 0));
        } catch (err) {
            setError(err.response?.data?.message || err.message || 'Unable to load renewal statuses.');
        } finally {
            setLoading(false);
        }
    }, [filters.search, filters.status, page, pageSize]);

    useEffect(() => {
        loadStatuses();
    }, [loadStatuses]);

    const openForm = (status = null) => {
        setEditingStatus(status);
        setForm(status ? {
            status_name: status.status_name || '',
            status_type: status.status_type || 'Open',
            color: status.color || '#6c757d',
            display_order: String(status.display_order ?? 0),
        } : initialForm);
        setError('');
        setMessage('');
        setModalOpen(true);
    };

    const closeForm = () => {
        if (saving) return;
        setModalOpen(false);
        setEditingStatus(null);
        setForm(initialForm);
    };

    const saveStatus = async (event) => {
        event.preventDefault();
        const displayOrder = Number(form.display_order);
        if (!form.status_name.trim()) {
            setError('Enter a renewal status name.');
            return;
        }
        if (!Number.isInteger(displayOrder) || displayOrder < 0) {
            setError('Display order must be a whole number greater than or equal to zero.');
            return;
        }
        setSaving(true);
        setError('');
        try {
            const response = await api.post('/renewal_followups/status_save.php', {
                ...(editingStatus ? { id: editingStatus.id } : {}),
                status_name: form.status_name.trim(),
                status_type: form.status_type,
                color: form.color,
                display_order: displayOrder,
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to save renewal status.');
            }
            setModalOpen(false);
            setEditingStatus(null);
            setForm(initialForm);
            setMessage(response.data.message || 'Renewal status saved.');
            setLoading(true);
            await loadStatuses();
        } catch (err) {
            setError(err.response?.data?.message || err.message || 'Unable to save renewal status.');
        } finally {
            setSaving(false);
        }
    };

    const toggleStatus = async (statusRow) => {
        const nextStatus = statusRow.status === 'Active' ? 'Inactive' : 'Active';
        const confirmed = await confirm({
            title: `${nextStatus === 'Inactive' ? 'Deactivate' : 'Activate'} Renewal Status`,
            message: nextStatus === 'Inactive'
                ? `Deactivate "${statusRow.status_name}"? Existing follow-up history will keep this status.`
                : `Activate "${statusRow.status_name}" so it can be selected in follow-ups?`,
            confirmLabel: nextStatus === 'Inactive' ? 'Deactivate' : 'Activate',
            confirmClassName: nextStatus === 'Inactive' ? 'btn-danger' : 'btn-primary'
        });
        if (!confirmed) return;
        try {
            const response = await api.post('/renewal_followups/status_toggle.php', {
                id: statusRow.id,
                status: nextStatus
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to update renewal status.');
            }
            setMessage(response.data.message || 'Renewal status updated.');
            setLoading(true);
            await loadStatuses();
        } catch (err) {
            setError(err.response?.data?.message || err.message || 'Unable to update renewal status.');
        }
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Renewal Statuses</h2>
                    <p className="page-subtitle">Manage the status options available on Renewal Follow-ups.</p>
                </div>
                {canAdd && (
                    <button type="button" className="btn btn-primary" onClick={() => openForm()}>
                        <Plus size={16} /> Add Status
                    </button>
                )}
            </div>

            {message && <div className="alert alert-success renewal-status-message">{message}</div>}
            {error && !modalOpen && <div className="alert alert-danger renewal-status-message" role="alert">{error}</div>}

            <div className="card renewal-status-card">
                <TableFilterBar
                    filters={filters}
                    onChange={(nextFilters) => {
                        if (nextFilters.search !== filters.search || nextFilters.status !== filters.status) {
                            setLoading(true);
                        }
                        setError('');
                        setFilters(nextFilters);
                        setPage(1);
                    }}
                    onReset={() => {
                        if (filters.search !== '' || filters.status !== '' || page !== 1) {
                            setLoading(true);
                        }
                        setError('');
                        setFilters(emptyTableFilters());
                        setPage(1);
                    }}
                    items={statuses}
                    showStatus
                    statusOptions={['Active', 'Inactive']}
                    searchPlaceholder="Search renewal statuses..."
                />
                <div className="table-container renewal-status-table-container">
                    <table className="renewal-status-table">
                        <thead>
                            <tr>
                                <th>S.No</th>
                                <th>Status Name</th>
                                <th>Status Type</th>
                                <th>Color</th>
                                <th>Display Order</th>
                                <th>Option State</th>
                                <th>Created</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan="8" className="renewal-status-empty">Loading renewal statuses...</td></tr>
                            ) : statuses.length === 0 ? (
                                <tr><td colSpan="8" className="renewal-status-empty">
                                    {error ? 'Renewal statuses could not be loaded.' : 'No renewal statuses configured yet. Add the options employees should use on follow-ups.'}
                                </td></tr>
                            ) : statuses.map((status, index) => (
                                <tr key={status.id}>
                                    <td>{(page - 1) * pageSize + index + 1}</td>
                                    <td><strong>{status.status_name}</strong></td>
                                    <td>{status.status_type}</td>
                                    <td>
                                        <span className="renewal-status-color">
                                            <span className="renewal-status-color-swatch" style={{ backgroundColor: status.color }} />
                                            {status.color}
                                        </span>
                                    </td>
                                    <td>{Number(status.display_order)}</td>
                                    <td><span className={`renewal-status-state ${status.status === 'Active' ? 'active' : 'inactive'}`}>{status.status}</span></td>
                                    <td>{formatDate(status.created_at)}</td>
                                    <td>
                                        <div className="renewal-status-actions">
                                            {canEdit && (
                                                <button type="button" className="renewal-status-action edit" onClick={() => openForm(status)} aria-label={`Edit ${status.status_name}`} title="Edit status">
                                                    <Pencil size={17} />
                                                </button>
                                            )}
                                            {canActivate && (
                                                <button
                                                    type="button"
                                                    className={`renewal-status-action ${status.status === 'Active' ? 'deactivate' : 'activate'}`}
                                                    onClick={() => toggleStatus(status)}
                                                    aria-label={`${status.status === 'Active' ? 'Deactivate' : 'Activate'} ${status.status_name}`}
                                                    title={`${status.status === 'Active' ? 'Deactivate' : 'Activate'} status`}
                                                >
                                                    <Power size={17} />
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
                    pageSize={pageSize}
                    totalItems={total}
                    onPageChange={(value) => {
                        if (value !== page) {
                            setLoading(true);
                            setPage(value);
                        }
                    }}
                    onPageSizeChange={(value) => {
                        if (value !== pageSize) {
                            setLoading(true);
                            setPageSize(value);
                            setPage(1);
                        }
                    }}
                    itemName="statuses"
                />
            </div>

            <Modal
                isOpen={modalOpen}
                onClose={closeForm}
                title={editingStatus ? 'Edit Renewal Status' : 'Add Renewal Status'}
                maxWidth="620px"
                footer={(
                    <>
                        <button type="button" className="btn btn-outline" onClick={closeForm} disabled={saving}>Cancel</button>
                        <button type="submit" form="renewal-status-form" className="btn btn-primary" disabled={saving}>
                            {saving ? 'Saving...' : editingStatus ? 'Update Status' : 'Save Status'}
                        </button>
                    </>
                )}
            >
                {error && modalOpen && <div className="alert alert-danger" role="alert">{error}</div>}
                <form id="renewal-status-form" className="renewal-status-form" onSubmit={saveStatus}>
                    <label className="form-group">
                        <span className="form-label">Status Name <span className="required">*</span></span>
                        <input
                            className="form-control"
                            maxLength={100}
                            value={form.status_name}
                            onChange={(event) => setForm((current) => ({ ...current, status_name: event.target.value }))}
                            required
                        />
                    </label>
                    <label className="form-group">
                        <span className="form-label">Status Type <span className="required">*</span></span>
                        <select
                            className="form-control"
                            value={form.status_type}
                            onChange={(event) => setForm((current) => ({ ...current, status_type: event.target.value }))}
                            required
                        >
                            {statusTypes.map((type) => <option key={type} value={type}>{type}</option>)}
                        </select>
                    </label>
                    <label className="form-group">
                        <span className="form-label">Color <span className="required">*</span></span>
                        <span className="renewal-status-color-input">
                            <input
                                type="color"
                                value={form.color}
                                onChange={(event) => setForm((current) => ({ ...current, color: event.target.value }))}
                                required
                            />
                            <span>{form.color}</span>
                        </span>
                    </label>
                    <label className="form-group">
                        <span className="form-label">Display Order</span>
                        <input
                            type="number"
                            min="0"
                            step="1"
                            className="form-control"
                            value={form.display_order}
                            onChange={(event) => setForm((current) => ({ ...current, display_order: event.target.value }))}
                        />
                    </label>
                </form>
            </Modal>
            {confirmationDialog}
        </div>
    );
};

export default RenewalStatusPage;
