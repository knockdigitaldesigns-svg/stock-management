import { useCallback, useEffect, useState } from 'react';
import { Clock3, Eye, RefreshCw, Users } from 'lucide-react';
import { Link, useNavigate } from 'react-router-dom';
import api from '../../services/api';
import Modal from '../../components/Modal/Modal';
import Pagination from '../../components/Pagination/Pagination';
import { useAuth } from '../../context/AuthContext';
import { formatDate } from '../../utils/date';
import './RenewalFollowupsPage.css';

const initialForm = {
    renewal_status_id: '',
    remarks: '',
    next_followup_date: '',
    next_followup_time: ''
};
const followupViews = ['Today', 'Upcoming', 'Overdue', 'Completed'];
const emptySummary = { Today: 0, Upcoming: 0, Overdue: 0, Completed: 0 };

const RenewalFollowupsPage = () => {
    const { hasPermission, refreshPermissions } = useAuth();
    const navigate = useNavigate();
    const [renewals, setRenewals] = useState([]);
    const [statuses, setStatuses] = useState([]);
    const [search, setSearch] = useState('');
    const [appliedSearch, setAppliedSearch] = useState('');
    const [view, setView] = useState('Today');
    const [summary, setSummary] = useState(emptySummary);
    const [statusFilter, setStatusFilter] = useState('');
    const [appliedStatusFilter, setAppliedStatusFilter] = useState('');
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [total, setTotal] = useState(0);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const [followupRenewal, setFollowupRenewal] = useState(null);
    const [form, setForm] = useState(initialForm);
    const [historyRenewal, setHistoryRenewal] = useState(null);
    const [history, setHistory] = useState([]);
    const [historyPage, setHistoryPage] = useState(1);
    const [historyPageSize, setHistoryPageSize] = useState(10);
    const [historyTotal, setHistoryTotal] = useState(0);
    const [historyLoading, setHistoryLoading] = useState(false);
    const canEdit = hasPermission('renewal_followups.add');
    const canManageStatuses = hasPermission('renewal_followup_statuses.view');

    const loadStatuses = useCallback(async () => {
        try {
            const response = await api.get('/renewal_followups/status_options.php');
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to load renewal statuses.');
            }
            setStatuses(response.data.data?.statuses || []);
        } catch (err) {
            setError(err.response?.data?.message || err.message || 'Unable to load renewal statuses.');
        }
    }, []);

    const loadRenewals = useCallback(async (requestedPage = page) => {
        try {
            const response = await api.get('/renewal_followups/list.php', {
                params: {
                    page: requestedPage,
                    page_size: pageSize,
                    view,
                    search: appliedSearch,
                    status_id: appliedStatusFilter
                }
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to load renewal follow-ups.');
            }
            setError('');
            const data = response.data.data || {};
            const pagination = data.pagination || {};
            const totalPages = Math.max(1, Number(pagination.total_pages || 1));
            if (requestedPage > totalPages) {
                setPage(totalPages);
                return;
            }
            setRenewals(data.renewals || []);
            setTotal(Number(pagination.total || 0));
            setSummary({
                Today: Number(data.summary?.today || 0),
                Upcoming: Number(data.summary?.upcoming || 0),
                Overdue: Number(data.summary?.overdue || 0),
                Completed: Number(data.summary?.completed || 0)
            });
            if (Number(pagination.page || requestedPage) !== requestedPage) {
                setPage(Number(pagination.page || 1));
            }
        } catch (err) {
            setError(err.response?.data?.message || err.message || 'Unable to load renewal follow-ups.');
        } finally {
            setLoading(false);
        }
    }, [appliedSearch, appliedStatusFilter, page, pageSize, view]);

    useEffect(() => {
        loadStatuses();
    }, [loadStatuses]);

    useEffect(() => {
        loadRenewals(page);
    }, [loadRenewals, page]);

    useEffect(() => {
        if (!historyRenewal) return undefined;
        let active = true;
        const loadHistory = async () => {
            setHistoryLoading(true);
            try {
                const response = await api.get('/renewal_followups/history.php', {
                    params: {
                        renewal_id: historyRenewal.renewal_id,
                        page: historyPage,
                        page_size: historyPageSize
                    }
                });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to load follow-up history.');
                }
                if (active) {
                    const data = response.data.data || {};
                    setHistory(data.history || []);
                    setHistoryTotal(Number(data.pagination?.total || 0));
                }
            } catch (err) {
                if (active) setError(err.response?.data?.message || err.message || 'Unable to load follow-up history.');
            } finally {
                if (active) setHistoryLoading(false);
            }
        };
        loadHistory();
        return () => {
            active = false;
        };
    }, [historyRenewal, historyPage, historyPageSize]);

    const applyFilters = (event) => {
        event.preventDefault();
        const nextSearch = search.trim();
        if (nextSearch !== appliedSearch || statusFilter !== appliedStatusFilter || page !== 1) {
            setLoading(true);
        }
        setError('');
        setPage(1);
        setAppliedSearch(nextSearch);
        setAppliedStatusFilter(statusFilter);
    };

    const resetFilters = () => {
        if (appliedSearch !== '' || appliedStatusFilter !== '' || page !== 1) {
            setLoading(true);
        }
        setError('');
        setSearch('');
        setStatusFilter('');
        setAppliedSearch('');
        setAppliedStatusFilter('');
        setPage(1);
    };

    const openFollowup = (renewal) => {
        const activeStatusIds = new Set(statuses.map((status) => String(status.id)));
        const currentStatusId = activeStatusIds.has(String(renewal.renewal_status_id))
            ? String(renewal.renewal_status_id)
            : String(statuses[0]?.id || '');
        setForm({
            ...initialForm,
            renewal_status_id: currentStatusId
        });
        setFollowupRenewal(renewal);
        setError('');
    };

    const saveFollowup = async (event) => {
        event.preventDefault();
        if (!followupRenewal || !form.renewal_status_id || !form.remarks.trim()) {
            setError('Select a renewal status and enter follow-up remarks.');
            return;
        }
        setSaving(true);
        setError('');
        setMessage('');
        try {
            const response = await api.post('/renewal_followups/save.php', {
                renewal_id: Number(followupRenewal.renewal_id),
                renewal_status_id: Number(form.renewal_status_id),
                remarks: form.remarks.trim(),
                next_followup_date: form.next_followup_date || null,
                next_followup_time: form.next_followup_date ? form.next_followup_time || null : null
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to save renewal follow-up.');
            }
            const renewalId = Number(followupRenewal.renewal_id);
            setFollowupRenewal(null);
            setMessage(response.data.message || 'Renewal follow-up saved.');
            if (isResolvedStatus) {
                try {
                    await refreshPermissions();
                } catch {
                    // The renewal page will refresh permissions through AuthContext.
                }
                const canOpenRenewalAction = hasPermission('customer_renewals.view')
                    || hasPermission('customer_renewals.edit')
                    || hasPermission('customer_renewals.renew')
                    || hasPermission('renewals.view')
                    || hasPermission('renewals.edit');
                if (!canOpenRenewalAction) {
                    setMessage('Renewal follow-up resolved. This role does not have renewal edit permission.');
                    setLoading(true);
                    await loadRenewals(page);
                    return;
                }
                navigate('/customer-management/renewals', {
                    state: {
                        renewalEditId: renewalId,
                        requireRenewalSubmit: true
                    }
                });
                return;
            }
            setLoading(true);
            await loadRenewals(page);
        } catch (err) {
            setError(err.response?.data?.message || err.message || 'Unable to save renewal follow-up.');
        } finally {
            setSaving(false);
        }
    };

    const closeFollowup = () => {
        if (saving) return;
        setFollowupRenewal(null);
        setForm(initialForm);
        setError('');
    };
    const selectedFollowupStatus = statuses.find(
        (status) => String(status.id) === String(form.renewal_status_id)
    );
    const isResolvedStatus = selectedFollowupStatus?.status_type === 'Resolved';

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Renewal Follow-ups</h2>
                    <p className="page-subtitle">Follow up on renewals assigned to you and record the next contact.</p>
                </div>
                <button type="button" className="btn btn-outline" onClick={() => {
                    setLoading(true);
                    setError('');
                    loadRenewals(page);
                }} disabled={loading}>
                    <RefreshCw size={16} /> Refresh
                </button>
            </div>

            {message && <div className="alert alert-success renewal-followup-message">{message}</div>}
            {error && !followupRenewal && !historyRenewal && <div className="alert alert-danger renewal-followup-message" role="alert">{error}</div>}

            {statuses.length === 0 && (
                <div className="alert alert-warning renewal-followup-message">
                    No active renewal statuses are configured.
                    {canManageStatuses && <> <Link to="/customer-management/renewal-statuses">Open Renewal Statuses</Link> to add one.</>}
                    {!canManageStatuses && ' Ask an administrator to add one.'}
                </div>
            )}

            <div className="card renewal-followups-card">
                <form className="renewal-followup-filters" onSubmit={applyFilters}>
                    <label className="form-group">
                        <span className="form-label">Search</span>
                        <input
                            type="search"
                            className="form-control"
                            placeholder="Customer, mobile, vehicle, IMEI or SIM"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                        />
                    </label>
                    <label className="form-group">
                        <span className="form-label">Renewal Status</span>
                        <select className="form-control" value={statusFilter} onChange={(event) => setStatusFilter(event.target.value)}>
                            <option value="">All statuses</option>
                            {statuses.map((status) => <option key={status.id} value={status.id}>{status.status_name} ({status.status_type})</option>)}
                        </select>
                    </label>
                    <div className="renewal-followup-filter-actions">
                        <button type="submit" className="btn btn-primary" disabled={loading}>Search</button>
                        <button type="button" className="btn btn-outline" onClick={resetFilters} disabled={loading}>Reset</button>
                    </div>
                </form>

                <div className="renewal-followup-toolbar">
                    <span>{total} assigned {total === 1 ? 'renewal' : 'renewals'}</span>
                    {canManageStatuses && <Link to="/customer-management/renewal-statuses">Manage Renewal Statuses</Link>}
                </div>

                <div className="renewal-followup-tabs" role="tablist" aria-label="Renewal follow-up views">
                    {followupViews.map((item) => (
                        <button
                            key={item}
                            type="button"
                            role="tab"
                            aria-selected={view === item}
                            className={`renewal-followup-tab${view === item ? ' active' : ''}`}
                            onClick={() => {
                                if (view === item) return;
                                setLoading(true);
                                setError('');
                                setView(item);
                                setPage(1);
                            }}
                        >
                            {item} <span>{summary[item]}</span>
                        </button>
                    ))}
                </div>

                <div className="table-container renewal-followup-table-container">
                    <table className="renewal-followup-table">
                        <thead>
                            <tr>
                                <th>Customer / Mobile</th>
                                <th>Vehicle</th>
                                <th>Renewal Date</th>
                                <th>SIM Status</th>
                                <th>Renewal Status</th>
                                <th>Remarks</th>
                                <th>Next Follow-up</th>
                                <th>Assigned To</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan="9" className="renewal-followup-empty">Loading renewal follow-ups...</td></tr>
                            ) : renewals.length === 0 ? (
                                <tr><td colSpan="9" className="renewal-followup-empty">No assigned renewals match these filters.</td></tr>
                            ) : renewals.map((renewal) => (
                                <tr key={renewal.renewal_id}>
                                    <td>
                                        <strong>{renewal.username}</strong>
                                        <small>{renewal.primary_mobile_no || '—'}</small>
                                    </td>
                                    <td>
                                        <strong>{renewal.vehicle_no || '—'}</strong>
                                        <small>IMEI: {renewal.imei_no || '—'}</small>
                                    </td>
                                    <td>{formatDate(renewal.next_renewal_date)}</td>
                                    <td>{renewal.sim_status || '—'}</td>
                                    <td>
                                        {renewal.renewal_followup_status
                                            ? (
                                                <div className="renewal-followup-status-cell">
                                                    <span
                                                        className={`renewal-followup-status ${renewal.renewal_followup_status_state === 'Inactive' ? 'inactive' : ''}`}
                                                        style={{ '--renewal-followup-status-color': renewal.renewal_followup_status_color || '#64748b' }}
                                                    >
                                                        {renewal.renewal_followup_status}
                                                    </span>
                                                    <small>{renewal.renewal_followup_status_type || 'Open'}</small>
                                                </div>
                                            )
                                            : <span className="renewal-followup-not-started">Not started</span>}
                                    </td>
                                    <td className="renewal-followup-remarks">{renewal.remarks || '—'}</td>
                                    <td>
                                        {renewal.next_followup_date ? (
                                            <span className="renewal-followup-date">
                                                <Clock3 size={14} />
                                                {formatDate(renewal.next_followup_date)}{renewal.next_followup_time ? ` ${String(renewal.next_followup_time).slice(0, 5)}` : ''}
                                            </span>
                                        ) : '—'}
                                    </td>
                                    <td><span className="renewal-followup-assignee"><Users size={14} />{renewal.assigned_employee || '—'}</span></td>
                                    <td>
                                        <div className="renewal-followup-actions">
                                            {canEdit && view !== 'Completed' && (
                                                <button type="button" className="btn btn-primary" onClick={() => openFollowup(renewal)} disabled={statuses.length === 0}>
                                                    Follow-up
                                                </button>
                                            )}
                                            <button
                                                type="button"
                                                className="btn btn-outline"
                                                onClick={() => {
                                                    setHistoryPage(1);
                                                    setError('');
                                                    setHistoryRenewal(renewal);
                                                }}
                                                title={`View follow-up history for ${renewal.username}`}
                                            >
                                                <Eye size={14} /> History
                                            </button>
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
                            setError('');
                            setPage(value);
                        }
                    }}
                    onPageSizeChange={(value) => {
                        if (value !== pageSize) {
                            setLoading(true);
                            setError('');
                            setPageSize(value);
                            setPage(1);
                        }
                    }}
                    itemName="renewals"
                />
            </div>

            <Modal
                isOpen={Boolean(followupRenewal)}
                onClose={closeFollowup}
                title="Record Renewal Follow-up"
                maxWidth="680px"
                footer={(
                    <>
                        <button type="button" className="btn btn-outline" onClick={closeFollowup} disabled={saving}>Cancel</button>
                        <button type="submit" form="renewal-followup-form" className="btn btn-primary" disabled={saving || statuses.length === 0}>
                            {saving ? 'Saving...' : 'Save Follow-up'}
                        </button>
                    </>
                )}
            >
                {error && followupRenewal && <div className="alert alert-danger" role="alert">{error}</div>}
                {followupRenewal && (
                    <>
                        <div className="renewal-followup-modal-customer">
                            <strong>{followupRenewal.username}</strong>
                            <span>{followupRenewal.vehicle_no || '—'} · Renewal {formatDate(followupRenewal.next_renewal_date)}</span>
                        </div>
                        <form id="renewal-followup-form" className="renewal-followup-form" onSubmit={saveFollowup}>
                            <label className="form-group">
                                <span className="form-label">Renewal Status <span className="required">*</span></span>
                                <select
                                    className="form-control"
                                    value={form.renewal_status_id}
                                    onChange={(event) => {
                                        const status = statuses.find((item) => String(item.id) === event.target.value);
                                        setForm((current) => ({
                                            ...current,
                                            renewal_status_id: event.target.value,
                                            ...(status?.status_type === 'Resolved'
                                                ? { next_followup_date: '', next_followup_time: '' }
                                                : {})
                                        }));
                                    }}
                                    required
                                >
                                    <option value="">Select renewal status</option>
                                    {statuses.map((status) => <option key={status.id} value={status.id}>{status.status_name} ({status.status_type})</option>)}
                                </select>
                            </label>
                            <label className="form-group">
                                <span className="form-label">Remarks <span className="required">*</span></span>
                                <textarea
                                    className="form-control"
                                    rows="4"
                                    maxLength={5000}
                                    value={form.remarks}
                                    onChange={(event) => setForm((current) => ({ ...current, remarks: event.target.value }))}
                                    required
                                />
                            </label>
                            <div className="renewal-followup-schedule">
                                {isResolvedStatus && (
                                    <p className="renewal-followup-resolved-note">
                                        Resolved status moves this renewal to Completed. A next follow-up cannot be scheduled.
                                    </p>
                                )}
                                <label className="form-group">
                                    <span className="form-label">Next Follow-up Date</span>
                                    <input
                                        type="date"
                                        className="form-control"
                                        value={form.next_followup_date}
                                        disabled={isResolvedStatus}
                                        onChange={(event) => setForm((current) => ({
                                            ...current,
                                            next_followup_date: event.target.value,
                                            next_followup_time: event.target.value ? current.next_followup_time : ''
                                        }))}
                                    />
                                </label>
                                <label className="form-group">
                                    <span className="form-label">Next Follow-up Time</span>
                                    <input
                                        type="time"
                                        className="form-control"
                                        value={form.next_followup_time}
                                        onChange={(event) => setForm((current) => ({ ...current, next_followup_time: event.target.value }))}
                                        disabled={!form.next_followup_date || isResolvedStatus}
                                    />
                                </label>
                            </div>
                        </form>
                    </>
                )}
            </Modal>

            <Modal
                isOpen={Boolean(historyRenewal)}
                onClose={() => {
                    setHistoryRenewal(null);
                    setHistory([]);
                    setError('');
                }}
                title={`Renewal Follow-up History${historyRenewal ? `: ${historyRenewal.username}` : ''}`}
                maxWidth="760px"
            >
                {error && historyRenewal && <div className="alert alert-danger" role="alert">{error}</div>}
                {historyLoading ? (
                    <p className="renewal-followup-empty">Loading follow-up history...</p>
                ) : history.length === 0 ? (
                    <p className="renewal-followup-empty">No follow-ups have been recorded for this renewal.</p>
                ) : (
                    <ol className="renewal-followup-history">
                        {history.map((entry) => (
                            <li key={entry.id}>
                                <div className="renewal-followup-history-heading">
                                    <span>
                                        <strong className="renewal-followup-history-status" style={{ '--renewal-followup-status-color': entry.color || '#64748b' }}>{entry.status_name}</strong>
                                        <small>{entry.status_type}</small>
                                    </span>
                                    <time>{formatDate(entry.created_at)} {String(entry.created_at).slice(11, 16)}</time>
                                </div>
                                <p>{entry.remarks}</p>
                                <small>
                                    Next follow-up: {entry.next_followup_date
                                        ? `${formatDate(entry.next_followup_date)}${entry.next_followup_time ? ` ${String(entry.next_followup_time).slice(0, 5)}` : ''}`
                                        : 'Not scheduled'}
                                    {entry.recorded_by ? ` · Recorded by ${entry.recorded_by}` : ''}
                                </small>
                            </li>
                        ))}
                    </ol>
                )}
                <Pagination
                    currentPage={historyPage}
                    pageSize={historyPageSize}
                    totalItems={historyTotal}
                    onPageChange={setHistoryPage}
                    onPageSizeChange={(value) => {
                        setHistoryPageSize(value);
                        setHistoryPage(1);
                    }}
                    itemName="follow-ups"
                />
            </Modal>
        </div>
    );
};

export default RenewalFollowupsPage;
