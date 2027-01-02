import { useCallback, useEffect, useState } from 'react';
import { RefreshCw, Search } from 'lucide-react';
import api from '../../services/api';
import { formatDate, formatDateTime } from '../../utils/date';
import {
    formatInstallerOption,
    sortInstallersByLocation
} from '../../utils/installationLocation';
import { useConfirmation } from '../../components/Modal/useConfirmation';
import Pagination from '../../components/Pagination/Pagination';
import SearchableDropdown from '../../components/SearchableDropdown/SearchableDropdown';
import usePagination from '../../hooks/usePagination';
import { useAuth } from '../../context/AuthContext';
import './ClosureWorkflowPages.css';

const toDateTimeLocal = (value) => String(value || '').replace(' ', 'T').slice(0, 16);

const AssignedInstallationsPage = () => {
    const { hasPermission } = useAuth();
    const { confirm, confirmationDialog } = useConfirmation();
    const canAssignInstallations = hasPermission('crm_installations.assign')
        || hasPermission('crm_installations.manage');
    const [assignments, setAssignments] = useState([]);
    const [searchInput, setSearchInput] = useState('');
    const [search, setSearch] = useState('');
    const [installers, setInstallers] = useState([]);
    const [selections, setSelections] = useState({});
    const [loading, setLoading] = useState(true);
    const [savingId, setSavingId] = useState(null);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const [total, setTotal] = useState(0);
    const {
        page,
        setPage,
        pageSize,
        setPageSize,
        setTotalItems
    } = usePagination(assignments, 10, [], true);

    const loadAssignments = useCallback(async () => {
        if (!canAssignInstallations) return;
        try {
            const response = await api.get('/crm_closures/assignments.php', {
                params: { page, page_size: pageSize, search }
            });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to load installation assignments.');
                return;
            }
            const loaded = response.data.data?.assignments || [];
            const loadedTotal = Number(response.data.data?.pagination?.total || 0);
            setAssignments(loaded);
            setTotal(loadedTotal);
            setTotalItems(loadedTotal);
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to load installation assignments.');
        } finally {
            setLoading(false);
        }
    }, [canAssignInstallations, page, pageSize, search, setTotalItems]);

    const loadInstallers = useCallback(async () => {
        if (!canAssignInstallations) return;
        try {
            const response = await api.get('/crm_closures/installers.php');
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to load installation personnel.');
                return;
            }
            setInstallers(response.data.data?.installers || []);
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to load installation personnel.');
        }
    }, [canAssignInstallations]);

    useEffect(() => {
        loadAssignments();
        loadInstallers();
    }, [loadAssignments, loadInstallers]);

    const getVisibleInstallers = (customerLocation) =>
        sortInstallersByLocation(
            installers.filter((installer) => installer.account_eligible),
            customerLocation
        );

    const refresh = () => {
        setLoading(true);
        setError('');
        setMessage('');
        loadAssignments();
        loadInstallers();
    };

    const applySearch = () => {
        setPage(1);
        setLoading(true);
        setError('');
        setSearch(searchInput.trim());
    };

    const reassign = async (assignment) => {
        const selection = selections[assignment.closure_id] || {};
        const currentPerson = `${assignment.installation_person_type}:${assignment.installation_person_id}`;
        const selectedPerson = selection.person || currentPerson;
        const isUnassigned = selectedPerson === '__unassigned__';
        const installer = installers.find(
            (item) => `${item.person_type}:${item.person_id}` === selectedPerson
        );
        const isSameAssignee = selectedPerson === currentPerson;
        if (!isUnassigned && !isSameAssignee && (!installer || !installer.account_eligible || !installer.user_id)) {
            setError(installer?.account_issue
                ? `${installer.person_name}: ${installer.account_issue}. Resolve the personnel-to-account link before reassignment.`
                : 'Select an installation person with a linked, authorized login account.');
            return;
        }
        const priority = selection.priority || assignment.installation_priority || 'Medium';
        const dueAt = selection.dueAt ?? toDateTimeLocal(assignment.installation_due_at);
        const notes = String(selection.notes ?? assignment.installation_assignment_notes ?? '').trim();

        const confirmed = await confirm({
            title: isUnassigned
                ? 'Unassign Installation'
                : isSameAssignee
                    ? 'Update Installation Assignment'
                    : 'Reassign Installation',
            message: isUnassigned
                ? `Unassign ${assignment.lead_name}'s installation? It will return to the pending approval queue.`
                : `${isSameAssignee
                    ? `Update ${assignment.lead_name}'s installation details?`
                    : `Reassign ${assignment.lead_name}'s installation to ${installer.person_name} (${installer.account_name})?`} Priority: ${priority}. Complete by: ${dueAt ? dueAt.replace('T', ' ') : 'No deadline set'}.${notes ? ` Notes for lead owner: ${notes}` : ''}`,
            confirmLabel: isUnassigned ? 'Unassign' : isSameAssignee ? 'Save Assignment' : 'Reassign & Save',
            confirmClassName: 'btn-primary'
        });
        if (!confirmed) return;

        setSavingId(assignment.closure_id);
        setError('');
        setMessage('');
        try {
            const response = await api.post('/crm_closures/assign.php', {
                closure_id: Number(assignment.closure_id),
                unassign: isUnassigned,
                installation_person_type: isUnassigned ? '' : (isSameAssignee ? assignment.installation_person_type : installer.person_type),
                installation_person_id: isUnassigned ? 0 : Number(isSameAssignee ? assignment.installation_person_id : installer.person_id),
                installation_person_user_id: isUnassigned ? 0 : Number(isSameAssignee ? assignment.installation_person_user_id : installer.user_id),
                installation_priority: priority,
                installation_due_at: dueAt,
                installation_assignment_notes: notes
            });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to update installation assignment.');
                return;
            }
            setMessage(response.data.message || 'Installation assignment updated successfully.');
            setSelections((current) => {
                const updated = { ...current };
                delete updated[assignment.closure_id];
                return updated;
            });
            await loadAssignments();
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to update installation assignment.');
        } finally {
            setSavingId(null);
        }
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Assigned Installations</h2>
                    <p className="page-subtitle">Reassign technicians or dealers and manage installation priority and deadlines.</p>
                </div>
                <button type="button" className="btn btn-outline" onClick={refresh} disabled={loading}>
                    <RefreshCw size={16} /> Refresh
                </button>
            </div>
            {message && <div className="alert alert-success" role="status">{message}</div>}
            {error && <div className="alert alert-danger" role="alert">{error}</div>}
            <section className="card closure-workflow-card">
                <div style={{ display: 'flex', gap: 8, padding: '16px 20px', alignItems: 'center' }}>
                    <div className="search-input-wrapper" style={{ maxWidth: 420, flex: 1 }}>
                        <Search size={16} className="search-icon" />
                        <input
                            className="form-control has-icon"
                            type="search"
                            aria-label="Search assigned installations"
                            placeholder="Customer, lead, mobile, vehicle, location or device"
                            value={searchInput}
                            onChange={(event) => setSearchInput(event.target.value)}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') applySearch();
                            }}
                        />
                    </div>
                    <button type="button" className="btn btn-primary" onClick={applySearch} disabled={loading}>
                        <Search size={16} /> Search
                    </button>
                </div>
                <div className="table-container">
                    <table className="table closure-workflow-table closure-reassignment-table">
                        <thead>
                            <tr>
                                <th>Customer / Lead</th>
                                <th>Vehicle / Device</th>
                                <th>Location</th>
                                <th>Current Assignee</th>
                                <th>Assignment / Priority / Deadline</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan="6">Loading assigned installations...</td></tr>
                            ) : assignments.length === 0 ? (
                                <tr><td colSpan="6">No installation assignments are available.</td></tr>
                            ) : assignments.map((assignment) => {
                                const selection = selections[assignment.closure_id] || {};
                                const currentPerson = `${assignment.installation_person_type}:${assignment.installation_person_id}`;
                                const selectedPerson = selection.person || currentPerson;
                                const visibleInstallers = getVisibleInstallers(assignment.location);
                                const selectedInstaller = installers.find((item) =>
                                    `${item.person_type}:${item.person_id}` === selectedPerson
                                );
                                const currentInstaller = installers.find((item) =>
                                    item.person_type === assignment.installation_person_type &&
                                    Number(item.person_id) === Number(assignment.installation_person_id)
                                );
                                const isSameAssignee = selectedPerson === currentPerson;
                                const isUnassigned = selectedPerson === '__unassigned__';

                                return (
                                    <tr key={assignment.closure_id}>
                                        <td data-label="Customer / Lead">
                                            {assignment.customer_name}
                                            <small style={{ display: 'block' }}>{assignment.lead_name} · {assignment.primary_mobile_no}</small>
                                        </td>
                                        <td data-label="Vehicle / Device">
                                            {assignment.device_assignments?.length
                                                ? assignment.device_assignments.map((device) => (
                                                    <small key={device.device_sequence} style={{ display: 'block' }}>
                                                        Vehicle {device.device_sequence}: {device.vehicle_number || '—'} · {device.vehicle_type || '—'} · {device.validity_months ? `${device.validity_months} months` : '—'} · {device.device_type || '—'}
                                                        {device.sale_amount !== null ? ` · ₹${Number(device.sale_amount).toFixed(2)}` : ''}
                                                    </small>
                                                ))
                                                : <>
                                                    {assignment.vehicle_number}
                                                    <small style={{ display: 'block' }}>{assignment.vehicle_type} · {assignment.device_type} × {assignment.device_count}</small>
                                                </>}
                                        </td>
                                        <td data-label="Location">{assignment.location}, {assignment.pincode}</td>
                                        <td data-label="Current Assignee">
                                            {currentInstaller?.person_name || assignment.installation_person_type}
                                            <small style={{ display: 'block' }}>{assignment.installation_person_type} · {formatDate(assignment.installation_assigned_at)}</small>
                                            <small style={{ display: 'block' }}>Priority: {assignment.installation_priority || 'Medium'}</small>
                                            <small style={{ display: 'block' }}>Complete by: {assignment.installation_due_at ? formatDateTime(assignment.installation_due_at) : 'No deadline set'}</small>
                                            <small style={{ display: 'block' }}>Status: {assignment.installation_status}</small>
                                        </td>
                                        <td data-label="Assignment / Priority / Deadline">
                                            <div className="closure-reassignment-controls">
                                                <div className="closure-installer-picker">
                                                    <SearchableDropdown
                                                        menuClassName="closure-installer-dropdown-menu"
                                                        options={[
                                                            { value: '__unassigned__', label: 'Unassigned' },
                                                            ...visibleInstallers.map((item) => ({
                                                                value: `${item.person_type}:${item.person_id}`,
                                                                label: formatInstallerOption(item, assignment.location)
                                                            }))
                                                        ]}
                                                        value={selectedPerson}
                                                        placeholder="Search or select installer"
                                                        aria-label={`New installer for ${assignment.lead_name}`}
                                                        onChange={(person) => setSelections((current) => ({
                                                            ...current,
                                                            [assignment.closure_id]: {
                                                                ...(current[assignment.closure_id] || {}),
                                                                person
                                                            }
                                                        }))}
                                                    />
                                                </div>
                                                {selectedInstaller && (
                                                    <>
                                                        <small className="closure-selected-installer">{formatInstallerOption(selectedInstaller, assignment.location)}</small>
                                                        <small>Linked authorized login: {selectedInstaller.account_name}</small>
                                                    </>
                                                )}
                                                {visibleInstallers.length === 0 && (
                                                    <small className="closure-filter-warning">No eligible active installation personnel are available.</small>
                                                )}
                                                <label>Installation Priority
                                                    <select
                                                        className="form-control"
                                                        value={selection.priority || assignment.installation_priority || 'Medium'}
                                                        onChange={(event) => setSelections((current) => ({
                                                            ...current,
                                                            [assignment.closure_id]: {
                                                                ...(current[assignment.closure_id] || {}),
                                                                priority: event.target.value
                                                            }
                                                        }))}
                                                    >
                                                        <option value="Low">Low</option>
                                                        <option value="Medium">Medium</option>
                                                        <option value="High">High</option>
                                                    </select>
                                                </label>
                                                <label>Complete By (optional)
                                                    <input
                                                        className="form-control"
                                                        type="datetime-local"
                                                        value={selection.dueAt ?? toDateTimeLocal(assignment.installation_due_at)}
                                                        onChange={(event) => setSelections((current) => ({
                                                            ...current,
                                                            [assignment.closure_id]: {
                                                                ...(current[assignment.closure_id] || {}),
                                                                dueAt: event.target.value
                                                            }
                                                        }))}
                                                    />
                                                </label>
                                                <label>Notes for Lead Owner (optional)
                                                    <textarea
                                                        className="form-control"
                                                        rows="2"
                                                        maxLength="2000"
                                                        value={selection.notes ?? assignment.installation_assignment_notes ?? ''}
                                                        disabled={savingId !== null || isUnassigned}
                                                        onChange={(event) => setSelections((current) => ({
                                                            ...current,
                                                            [assignment.closure_id]: {
                                                                ...(current[assignment.closure_id] || {}),
                                                                notes: event.target.value
                                                            }
                                                        }))}
                                                    />
                                                </label>
                                            </div>
                                        </td>
                                        <td data-label="Action">
                                            <button
                                                type="button"
                                                className="btn btn-outline"
                                                disabled={savingId !== null}
                                                onClick={() => reassign(assignment)}
                                            >
                                                {savingId === assignment.closure_id
                                                    ? 'Saving...'
                                                    : isUnassigned
                                                        ? 'Unassign'
                                                        : isSameAssignee
                                                            ? 'Save Assignment'
                                                            : 'Reassign & Save'}
                                            </button>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
                <Pagination
                    currentPage={page}
                    pageSize={pageSize}
                    totalItems={total}
                    onPageChange={setPage}
                    onPageSizeChange={setPageSize}
                    itemName="assignments"
                />
            </section>
            {confirmationDialog}
        </div>
    );
};

export default AssignedInstallationsPage;
