import { useCallback, useEffect, useState } from 'react';
import { Check, RefreshCw, X } from 'lucide-react';
import api from '../../services/api';
import { formatDate } from '../../utils/date';
import {
    formatInstallerOption,
    sortInstallersByLocation
} from '../../utils/installationLocation';
import { useConfirmation } from '../../components/Modal/useConfirmation';
import Pagination from '../../components/Pagination/Pagination';
import SearchableDropdown from '../../components/SearchableDropdown/SearchableDropdown';
import usePagination from '../../hooks/usePagination';
import './ClosureWorkflowPages.css';
import { useAuth } from '../../context/AuthContext';

const FormApprovalPage = () => {
    const { hasPermission } = useAuth();
    const { confirm, confirmationDialog } = useConfirmation();
    const canAssignInstallations = hasPermission('crm_installations.assign')
        || hasPermission('crm_installations.manage');
    const [submissions, setSubmissions] = useState([]);
    const [rejectedInstallations, setRejectedInstallations] = useState([]);
    const [locations, setLocations] = useState([]);
    const [rejectionReasons, setRejectionReasons] = useState({});
    const [installers, setInstallers] = useState([]);
    const [assignmentSelections, setAssignmentSelections] = useState({});
    const [requestLocationFilter, setRequestLocationFilter] = useState('');
    const [installerTypeFilter, setInstallerTypeFilter] = useState('');
    const [customerSearch, setCustomerSearch] = useState('');
    const [loading, setLoading] = useState(true);
    const [savingId, setSavingId] = useState(null);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const [pendingTotal, setPendingTotal] = useState(0);
    const {
        page: pendingPage,
        setPage: setPendingPage,
        pageSize: pendingPageSize,
        setPageSize: setPendingPageSize,
        setTotalItems: setPendingServerTotal
    } = usePagination(submissions, 10, [requestLocationFilter, customerSearch], true);

    const loadPending = useCallback(async () => {
        try {
            const response = await api.get('/crm_closures/pending.php', {
                params: {
                    page: pendingPage,
                    page_size: pendingPageSize,
                    location: requestLocationFilter,
                    search: customerSearch
                }
            });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to load pending closure forms.');
                return;
            }
            setSubmissions(response.data.data?.submissions || []);
            setLocations(response.data.data?.locations || []);
            const total = Number(response.data.data?.pagination?.total || 0);
            setPendingTotal(total);
            setPendingServerTotal(total);
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to load pending closure forms.');
        } finally {
            setLoading(false);
        }
    }, [pendingPage, pendingPageSize, requestLocationFilter, customerSearch, setPendingServerTotal]);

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

    const loadRejectedInstallations = useCallback(async () => {
        if (!canAssignInstallations) return;
        try {
            const response = await api.get('/crm_closures/rejected_installations.php');
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to load converted rejected vehicles.');
                return;
            }
            setRejectedInstallations(response.data.data?.installations || []);
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to load converted rejected vehicles.');
        }
    }, [canAssignInstallations]);

    const filteredSubmissions = submissions;

    const getVisibleInstallers = (customerLocation) =>
        sortInstallersByLocation(
            installers
                .filter((installer) => installer.account_eligible)
                .filter((installer) =>
                    !installerTypeFilter ||
                    installer.person_type === installerTypeFilter
                ),
            customerLocation
        );

    useEffect(() => {
        loadPending();
    }, [loadPending]);

    useEffect(() => {
        if (canAssignInstallations) loadInstallers();
    }, [canAssignInstallations, loadInstallers]);

    useEffect(() => {
        if (canAssignInstallations) loadRejectedInstallations();
    }, [canAssignInstallations, loadRejectedInstallations]);

    const refreshPending = () => {
        setLoading(true);
        setError('');
        loadPending();
        loadRejectedInstallations();
    };

    const reassignRejectedVehicle = async (item) => {
        const selectionKey = `rejected-${item.closure_id}-${item.device_sequence}`;
        const selectedPerson = assignmentSelections[selectionKey]?.person || '';
        const installer = installers.find(
            (person) => `${person.person_type}:${person.person_id}` === selectedPerson
        );
        if (!installer || !installer.account_eligible || !installer.user_id) {
            setError(installer?.account_issue
                ? `${installer.person_name}: ${installer.account_issue}. Resolve the personnel-to-account link before reassignment.`
                : 'Select an installation person with a linked, authorized login account.');
            return;
        }
        const confirmed = await confirm({
            title: 'Approve Rejected Vehicle',
            message: `Approve ${item.customer_name}'s corrected vehicle ${item.vehicle_number || 'without a vehicle number'} and assign it to ${installer.person_name} (${installer.account_name})? Other vehicles in this installation will remain unchanged.`,
            confirmLabel: 'Approve & Assign',
            confirmClassName: 'btn-primary'
        });
        if (!confirmed) return;

        setSavingId(selectionKey);
        setError('');
        setMessage('');
        try {
            const response = await api.post('/crm_closures/assign_device.php', {
                closure_id: Number(item.closure_id),
                device_sequence: Number(item.device_sequence),
                installation_person_type: installer.person_type,
                installation_person_id: Number(installer.person_id),
                installation_person_user_id: Number(installer.user_id)
            });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to assign converted vehicle.');
                return;
            }
            setMessage(response.data.message || 'Corrected vehicle approved and assigned successfully.');
            setAssignmentSelections((current) => {
                const updated = { ...current };
                delete updated[selectionKey];
                return updated;
            });
            await loadRejectedInstallations();
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to assign converted vehicle.');
        } finally {
            setSavingId(null);
        }
    };

    const decide = async (submission, decision) => {
        const reason = String(rejectionReasons[submission.id] || '').trim();
        if (decision === 'Reject' && !reason) {
            setError('Enter a rejection reason before rejecting the form.');
            return;
        }
        const assignment = assignmentSelections[submission.id] || {};
        const installationPriority = assignment.priority || 'Medium';
        const installationDueAt = assignment.dueAt || '';
        const installationNotes = String(assignment.notes || '').trim();
        const selectedInstaller = installers.find(
            (installer) => `${installer.person_type}:${installer.person_id}` === assignment.person
        );
        if (decision === 'Approve' && (!selectedInstaller || !selectedInstaller.account_eligible || !selectedInstaller.user_id)) {
            setError(selectedInstaller?.account_issue
                ? `${selectedInstaller.person_name}: ${selectedInstaller.account_issue}. Resolve the personnel-to-account link before approval.`
                : 'Select an installation person with a linked, authorized login account before approval.');
            return;
        }

        const confirmed = await confirm({
            title: decision === 'Approve' ? 'Approve & Assign Installation' : 'Reject Conversion Request',
            message: decision === 'Approve'
                ? `Approve ${submission.lead_name}'s conversion request and assign installation to ${selectedInstaller.person_name} (${selectedInstaller.account_name})? Priority: ${installationPriority}. Complete by: ${installationDueAt ? installationDueAt.replace('T', ' ') : 'No deadline set'}.${installationNotes ? ` Notes: ${installationNotes}` : ''}`
                : `Reject ${submission.lead_name}'s conversion request?`,
            confirmLabel: decision === 'Approve' ? 'Approve & Assign' : 'Reject Request',
            confirmClassName: decision === 'Approve' ? 'btn-primary' : 'btn-danger'
        });
        if (!confirmed) return;
        setSavingId(submission.id);
        setError('');
        setMessage('');
        try {
            const response = await api.post('/crm_closures/decide.php', {
                id: Number(submission.id),
                decision,
                rejection_reason: decision === 'Reject' ? reason : '',
                ...(decision === 'Approve' ? {
                    installation_person_type: selectedInstaller.person_type,
                    installation_person_id: Number(selectedInstaller.person_id),
                    installation_person_user_id: Number(selectedInstaller.user_id),
                    installation_priority: installationPriority,
                    installation_due_at: installationDueAt,
                    installation_assignment_notes: installationNotes
                } : {})
            });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to save the review decision.');
                return;
            }
            setMessage(response.data.message);
            if (decision === 'Approve') {
                setAssignmentSelections((current) => {
                    const updated = { ...current };
                    delete updated[submission.id];
                    return updated;
                });
            }
            await loadPending();
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to save the review decision.');
        } finally {
            setSavingId(null);
        }
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Form Approval</h2>
                    <p className="page-subtitle">Review lead conversion submissions before customer handoff.</p>
                </div>
                <button type="button" className="btn btn-outline" onClick={refreshPending} disabled={loading}>
                    <RefreshCw size={16} /> Refresh
                </button>
            </div>
            {message && (
                <div className="alert alert-success" role="status">
                    {message}
                </div>
            )}
            {error && <div className="alert alert-danger" role="alert">{error}</div>}
            {canAssignInstallations && (
                <section className="card closure-workflow-card">
                    <h3>Rejected Vehicle Resubmissions — Form Approval</h3>
                    <p className="page-subtitle">
                        Corrected vehicles resubmitted by their lead owner appear here. Approve and assign each vehicle independently; siblings remain unchanged.
                    </p>
                    <div className="table-container">
                        <table className="table closure-workflow-table">
                            <thead>
                                <tr>
                                    <th>Customer / Lead</th>
                                    <th>Vehicle</th>
                                    <th>Technician Note</th>
                                    <th>Rejected At</th>
                                    <th>Assign To</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rejectedInstallations.length === 0 ? (
                                    <tr><td colSpan="6">No rejected vehicle resubmissions are awaiting approval.</td></tr>
                                ) : rejectedInstallations.map((item) => {
                                    const selectionKey = `rejected-${item.closure_id}-${item.device_sequence}`;
                                    const selection = assignmentSelections[selectionKey] || {};
                                    const visibleInstallers = getVisibleInstallers(item.location);
                                    const selectedInstaller = installers.find((installer) =>
                                        `${installer.person_type}:${installer.person_id}` === selection.person
                                    );
                                    return (
                                        <tr key={selectionKey}>
                                            <td data-label="Customer / Lead">
                                                {item.customer_name || item.username || '—'}
                                                <small style={{ display: 'block' }}>{item.lead_name} · {item.lead_mobile}</small>
                                            </td>
                                            <td data-label="Vehicle">
                                                {item.vehicle_number || item.closure_vehicle_number || 'Vehicle number not entered'}
                                                <small style={{ display: 'block' }}>
                                                    Vehicle {item.device_sequence} · {item.vehicle_type} · {item.device_type} · {item.validity_months} Months · ₹{Number(item.sale_amount || 0).toFixed(2)}
                                                </small>
                                            </td>
                                            <td data-label="Technician Note">{item.technician_rejection_note || 'No note provided.'}</td>
                                            <td data-label="Rejected At">{formatDate(item.technician_rejected_at)}</td>
                                            <td data-label="Assign To">
                                                <div className="closure-installer-picker">
                                                    <SearchableDropdown
                                                        menuClassName="closure-installer-dropdown-menu"
                                                        options={visibleInstallers.map((installer) => ({
                                                            value: `${installer.person_type}:${installer.person_id}`,
                                                            label: formatInstallerOption(installer, item.location)
                                                        }))}
                                                        value={selection.person || ''}
                                                        placeholder="Search or select installer"
                                                        disabled={savingId !== null}
                                                        aria-label={`Installer for ${item.customer_name}, vehicle ${item.device_sequence}`}
                                                        onChange={(person) => setAssignmentSelections((current) => ({
                                                            ...current,
                                                            [selectionKey]: { ...(current[selectionKey] || {}), person }
                                                        }))}
                                                    />
                                                </div>
                                                {selectedInstaller && (
                                                    <small>Linked authorized login: {selectedInstaller.account_name}</small>
                                                )}
                                            </td>
                                            <td data-label="Action">
                                                <button
                                                    type="button"
                                                    className="btn btn-primary"
                                                    disabled={savingId !== null || !selectedInstaller}
                                                    onClick={() => reassignRejectedVehicle(item)}
                                                >
                                                    {savingId === selectionKey ? 'Approving...' : 'Approve & Assign'}
                                                </button>
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
            <section className="card closure-workflow-card">
                <div className="closure-approval-filters">
                    <label>
                        <span>Customer / Installation Location</span>
                        <input
                            className="form-control"
                            list="closure-location-options"
                            value={requestLocationFilter}
                            onChange={(event) => setRequestLocationFilter(event.target.value)}
                            placeholder="Filter pending requests"
                        />
                        <datalist id="closure-location-options">
                            {locations.map((location) => <option key={location} value={location} />)}
                        </datalist>
                    </label>
                    <label>
                        <span>Installation Personnel Type</span>
                        <select
                            className="form-control"
                            value={installerTypeFilter}
                            onChange={(event) => setInstallerTypeFilter(event.target.value)}
                        >
                            <option value="">All types</option>
                            <option value="Technician">Technician</option>
                            <option value="Onsite Dealer">Onsite Dealer</option>
                            <option value="Offsite Dealer">Offsite Dealer</option>
                        </select>
                    </label>
                    <label>
                        <span>Search Customer</span>
                        <input
                            className="form-control"
                            value={customerSearch}
                            onChange={(event) => {
                                setCustomerSearch(event.target.value);
                                setPendingPage(1);
                            }}
                            placeholder="Customer name or mobile number"
                        />
                    </label>
                    <button
                        type="button"
                        className="btn btn-outline"
                        onClick={() => {
                            setRequestLocationFilter('');
                            setInstallerTypeFilter('');
                            setCustomerSearch('');
                            setPendingPage(1);
                        }}
                    >
                        Clear filters
                    </button>
                </div>
                <div className="closure-location-note">
                    Showing {filteredSubmissions.length} of {pendingTotal} pending requests. Search matches customer name or mobile number; eligible installers are ordered by customer-location match and narrowed by personnel type.
                </div>
                <div className="table-container closure-approval-table-scroll">
                    <table className="table closure-workflow-table closure-approval-table">
                        <thead>
                            <tr>
                                <th>Lead</th><th>Contact</th><th>Campaign</th><th>Submitted By</th>
                                <th>Customer / Platform</th><th>Vehicle</th><th>Device / Amount</th>
                                <th>Submitted</th><th>Decision</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan="9">Loading approval queue...</td></tr>
                            ) : filteredSubmissions.length === 0 ? (
                            <tr><td colSpan="9">{pendingTotal === 0 && !requestLocationFilter && !customerSearch
                                    ? 'No closure submissions are awaiting approval.'
                                    : 'No pending requests match the selected customer or location filters.'}</td></tr>
                            ) : filteredSubmissions.map((submission) => (
                                <tr key={submission.id}>
                                    <td data-label="Lead">{submission.lead_name}<small style={{ display: 'block' }}>{submission.lead_status}</small></td>
                                    <td data-label="Contact">{submission.mobile_no}</td>
                                    <td data-label="Campaign">{submission.campaign_name || '—'}</td>
                                    <td data-label="Submitted By">{submission.submitted_by}<small style={{ display: 'block' }}>Assigned: {submission.assigned_employee}</small></td>
                                    <td data-label="Customer / Platform">
                                        <strong>Username:</strong> {submission.username || '—'}
                                        <small style={{ display: 'block' }}>Customer Mobile: {submission.customer_number || '—'}</small>
                                        <small style={{ display: 'block' }}>{submission.platform_name}</small>
                                        <small style={{ display: 'block' }}>{submission.location}, {submission.pincode}</small>
                                        <small style={{ display: 'block' }}>Lead contact: {submission.mobile_no}</small>
                                        {submission.email && <small style={{ display: 'block' }}>{submission.email}</small>}
                                        <small style={{ display: 'block' }}>Commitment: {formatDate(submission.commitment_date)}</small>
                                    </td>
                                    <td data-label="Vehicle">
                                        {submission.device_assignments?.length
                                            ? submission.device_assignments.map((device) => (
                                                <small key={device.device_sequence} style={{ display: 'block' }}>
                                                    Vehicle {device.device_sequence}: {device.vehicle_type || '—'} · {device.validity_months ? `${device.validity_months} months` : '—'} · {device.vehicle_number || '—'}
                                                </small>
                                            ))
                                            : <>{submission.vehicle_type}<small style={{ display: 'block' }}>{submission.vehicle_number}</small></>}
                                    </td>
                                    <td data-label="Device / Amount">
                                        {submission.device_assignments?.length
                                            ? submission.device_assignments.map((device) => (
                                                <small key={device.device_sequence} style={{ display: 'block' }}>
                                                    Vehicle {device.device_sequence}: {device.device_type || '—'}
                                                    {device.sale_amount !== null ? ` · ₹${Number(device.sale_amount).toFixed(2)}` : ''}
                                                </small>
                                            ))
                                            : <small style={{ display: 'block' }}>{submission.device_type} × {submission.device_count}</small>}
                                        <small style={{ display: 'block' }}>{submission.amount} ({submission.amount_status}{submission.amount_status === 'Partially Paid' && submission.amount_paid ? ` - ₹${Number(submission.amount_paid).toFixed(2)} paid` : ''})</small>
                                    </td>
                                    <td data-label="Submitted">{formatDate(submission.submitted_at)}</td>
                                    <td data-label="Decision">
                                        <div className="closure-approval-actions">
                                            {canAssignInstallations ? (() => {
                                                const assignment = assignmentSelections[submission.id] || {};
                                                const visibleInstallers = getVisibleInstallers(submission.location);
                                                const selectedInstaller = installers.find((installer) =>
                                                    `${installer.person_type}:${installer.person_id}` === assignment.person
                                                );
                                                return (
                                                    <>
                                                        <div className="closure-installer-picker">
                                                            <SearchableDropdown
                                                                menuClassName="closure-installer-dropdown-menu"
                                                                options={visibleInstallers.map((installer) => ({
                                                                    value: `${installer.person_type}:${installer.person_id}`,
                                                                    label: formatInstallerOption(installer, submission.location)
                                                                }))}
                                                                value={assignment.person || ''}
                                                                placeholder="Search or select installer"
                                                                disabled={savingId !== null}
                                                                aria-label={`Installation person for ${submission.lead_name}`}
                                                                onChange={(person) => {
                                                                    setAssignmentSelections((current) => ({
                                                                        ...current,
                                                                        [submission.id]: {
                                                                            ...(current[submission.id] || {}),
                                                                            person
                                                                        }
                                                                    }));
                                                                }}
                                                            />
                                                        </div>
                                                        {selectedInstaller && (
                                                            <>
                                                                <small className="closure-selected-installer">{formatInstallerOption(selectedInstaller, submission.location)}</small>
                                                                <small>Linked authorized login: {selectedInstaller.account_name}</small>
                                                            </>
                                                        )}
                                                        {visibleInstallers.length === 0 && (
                                                            <small className="closure-filter-warning">
                                                                No eligible active installation personnel are available.
                                                            </small>
                                                        )}
                                                        <label>Installation Priority
                                                            <select
                                                                className="form-control"
                                                                value={assignment.priority || 'Medium'}
                                                                disabled={savingId !== null}
                                                                onChange={(event) => setAssignmentSelections((current) => ({
                                                                    ...current,
                                                                    [submission.id]: {
                                                                        ...(current[submission.id] || {}),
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
                                                                value={assignment.dueAt || ''}
                                                                disabled={savingId !== null}
                                                                onChange={(event) => setAssignmentSelections((current) => ({
                                                                    ...current,
                                                                    [submission.id]: {
                                                                        ...(current[submission.id] || {}),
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
                                                                value={assignment.notes || ''}
                                                                disabled={savingId !== null}
                                                                onChange={(event) => setAssignmentSelections((current) => ({
                                                                    ...current,
                                                                    [submission.id]: {
                                                                        ...(current[submission.id] || {}),
                                                                        notes: event.target.value
                                                                    }
                                                                }))}
                                                            />
                                                        </label>
                                                        <small>Priority and deadline can also be updated after assignment.</small>
                                                        <button
                                                            type="button"
                                                            className="btn btn-primary"
                                                            disabled={savingId !== null || !selectedInstaller}
                                                            onClick={() => decide(submission, 'Approve')}
                                                        >
                                                            <Check size={15} /> {savingId === submission.id ? 'Saving...' : 'Approve & Assign Installation'}
                                                        </button>
                                                    </>
                                                );
                                            })() : <small>You do not have permission to assign installation personnel.</small>}
                                            <textarea
                                                className="form-control"
                                                rows="2"
                                                maxLength="2000"
                                                placeholder="Required rejection reason"
                                                value={rejectionReasons[submission.id] || ''}
                                                onChange={(event) => setRejectionReasons((current) => ({ ...current, [submission.id]: event.target.value }))}
                                                aria-label={`Rejection reason for ${submission.lead_name}`}
                                            />
                                            <button type="button" className="btn btn-outline" disabled={savingId !== null} onClick={() => decide(submission, 'Reject')}>
                                                <X size={15} /> Reject
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pagination
                    currentPage={pendingPage}
                    pageSize={pendingPageSize}
                    totalItems={pendingTotal}
                    onPageChange={setPendingPage}
                    onPageSizeChange={setPendingPageSize}
                    itemName="pending requests"
                />
            </section>
            {confirmationDialog}
        </div>
    );
};

export default FormApprovalPage;
