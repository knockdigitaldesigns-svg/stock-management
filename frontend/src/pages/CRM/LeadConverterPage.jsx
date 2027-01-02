import { useCallback, useEffect, useState } from 'react';
import { Check, RefreshCw } from 'lucide-react';
import { useLocation, useNavigate } from 'react-router-dom';
import api from '../../services/api';
import Pagination from '../../components/Pagination/Pagination';
import usePagination from '../../hooks/usePagination';
import { formatDate } from '../../utils/date';
import { useConfirmation } from '../../components/Modal/useConfirmation';
import InstallationVerificationCorrections from './InstallationVerificationCorrections';
import './ClosureWorkflowPages.css';

const emptyForm = {
    platform_id: '',
    customer_number: '',
    username: '',
    vehicle_type: '',
    vehicle_number: '',
    commitment_date: '',
    location: '',
    pincode: '',
    device_type: '',
    device_count: '1',
    device_assignments: [{ vehicle_number: '', vehicle_type: '', validity_months: '', device_type: '', sale_amount_id: '' }],
    validity_months: '',
    sale_amount_id: '',
    amount: '',
    amount_status: '',
    amount_paid: ''
};
const emptyCustomerLookup = { status: 'idle', username: '', usernames: [], conflict: false, message: '' };

const formatSaleAmount = (amount) => `₹${Number(amount).toLocaleString('en-IN', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
})}`;

const LeadConverterPage = () => {
    const location = useLocation();
    const navigate = useNavigate();
    const { confirm, confirmationDialog } = useConfirmation();
    const [leads, setLeads] = useState([]);
    const [platforms, setPlatforms] = useState([]);
    const [vehicleTypes, setVehicleTypes] = useState([]);
    const [deviceTypes, setDeviceTypes] = useState([]);
    const [validities, setValidities] = useState([]);
    const [deviceTypePrices, setDeviceTypePrices] = useState({});
    const [optionsLoaded, setOptionsLoaded] = useState(false);
    const [selectedLead, setSelectedLead] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [rejectedVehicleEdit, setRejectedVehicleEdit] = useState(null);
    const [customerLookup, setCustomerLookup] = useState(emptyCustomerLookup);
    const [notifications, setNotifications] = useState([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const {
        page,
        setPage,
        pageSize,
        setPageSize,
        setTotalItems,
        totalItems,
        paginatedItems
    } = usePagination(leads, 10, [], true);
    const isRejectedVehicleMode = Boolean(location.state?.rejectedVehicle || rejectedVehicleEdit);

    const loadData = useCallback(async () => {
        try {
            const [leadResponse, optionResponse, notificationResponse] = await Promise.all([
                api.get('/crm_closures/leads.php', { params: { page, page_size: pageSize } }),
                api.get('/crm_closures/options.php'),
                api.get('/crm_closures/notifications.php')
            ]);
            if (!leadResponse.data?.success || !optionResponse.data?.success || !notificationResponse.data?.success) {
                throw new Error(
                    leadResponse.data?.message ||
                    optionResponse.data?.message ||
                    notificationResponse.data?.message ||
                    'Unable to load lead converter data.'
                );
            }
            setLeads(leadResponse.data.data?.leads || []);
            setTotalItems(Number(leadResponse.data.data?.pagination?.total || 0));
            setPlatforms(optionResponse.data.data?.platforms || []);
            setVehicleTypes(optionResponse.data.data?.vehicle_types || []);
            setDeviceTypes(optionResponse.data.data?.device_types || []);
            setValidities(optionResponse.data.data?.validities || []);
            setDeviceTypePrices(optionResponse.data.data?.device_type_prices || {});
            setNotifications(notificationResponse.data.data?.notifications || []);
            setOptionsLoaded(true);
        } catch (err) {
            setError(err.response?.data?.message || err.message || 'Unable to load lead converter data.');
        } finally {
            setLoading(false);
        }
    }, [page, pageSize, setTotalItems]);

    const chooseLead = useCallback((lead) => {
        const prices = deviceTypePrices[lead.device_type] || [];
        const deviceCount = Math.max(1, Number(lead.device_count) || 1);
        const vehicleNumbers = String(lead.vehicle_number || '').split(',').map((number) => number.trim());
        const existingUnitAmount = Math.round((Number(lead.amount) / deviceCount) * 100) / 100;
        const matchingPrice = prices.find(
            (price) => Number(price.amount) === existingUnitAmount
        );
        const selectedPrice = matchingPrice || (prices.length === 1 ? prices[0] : null);
        const deviceAssignments = Array.from({ length: deviceCount }, (_, index) => {
            const savedAssignment = lead.device_assignments?.[index] || {};
            const assignmentType = savedAssignment.device_type || lead.device_type || '';
            const assignmentVehicleType = savedAssignment.vehicle_type || lead.vehicle_type || '';
            const assignmentValidity = savedAssignment.validity_months || lead.validity_months || '';
            const assignmentPrices = deviceTypePrices[assignmentType] || [];
            const savedPrice = assignmentPrices.find((price) => (
                (savedAssignment.sale_amount_id && String(price.id) === String(savedAssignment.sale_amount_id)) ||
                (savedAssignment.sale_amount !== null && savedAssignment.sale_amount !== undefined &&
                    Number(price.amount) === Number(savedAssignment.sale_amount))
            ));
            const hasSavedPrice = savedAssignment.sale_amount_id ||
                (savedAssignment.sale_amount !== null && savedAssignment.sale_amount !== undefined);
            const fallbackPrice = !hasSavedPrice && assignmentType === lead.device_type ? selectedPrice : null;
            return {
                vehicle_number: savedAssignment.vehicle_number || vehicleNumbers[index] || '',
                vehicle_type: assignmentVehicleType,
                validity_months: String(assignmentValidity || ''),
                device_type: assignmentType,
                sale_amount_id: savedPrice
                    ? String(savedPrice.id)
                    : (fallbackPrice ? String(fallbackPrice.id) : '')
            };
        });
        const prefilledAmount = deviceAssignments.every((assignment) => (
            (deviceTypePrices[assignment.device_type] || [])
                .some((price) => String(price.id) === assignment.sale_amount_id)
        ))
            ? deviceAssignments.reduce((total, assignment) => {
                const price = (deviceTypePrices[assignment.device_type] || [])
                    .find((item) => String(item.id) === assignment.sale_amount_id);
                return total + Number(price.amount);
            }, 0)
            : 0;
        setSelectedLead(lead);
        setForm({
            ...emptyForm,
            platform_id: lead.platform_id ? String(lead.platform_id) : '',
            customer_number: lead.customer_number || '',
            username: lead.username || '',
            vehicle_type: lead.vehicle_type || '',
            vehicle_number: deviceAssignments.map((assignment) => assignment.vehicle_number).join(','),
            commitment_date: lead.commitment_date || '',
            location: lead.closure_location || lead.location || '',
            pincode: lead.closure_pincode || lead.pincode || '',
            device_type: lead.device_type || '',
            device_count: String(deviceCount),
            device_assignments: deviceAssignments,
            validity_months: lead.validity_months ? String(lead.validity_months) : '',
            sale_amount_id: selectedPrice ? String(selectedPrice.id) : '',
            amount: prefilledAmount > 0 ? prefilledAmount.toFixed(2) : '',
            amount_status: lead.amount_status || '',
            amount_paid: lead.amount_paid ? String(lead.amount_paid) : ''
        });
        setCustomerLookup(emptyCustomerLookup);
        setMessage('');
        setError('');
    }, [deviceTypePrices]);

    const updateDeviceAssignments = (deviceAssignments, deviceCount = String(deviceAssignments.length)) => {
        const allPricesSelected = deviceAssignments.length > 0 && deviceAssignments.every((assignment) => (
            (deviceTypePrices[assignment.device_type] || [])
                .some((price) => String(price.id) === assignment.sale_amount_id)
        ));
        const totalAmount = deviceAssignments.reduce((total, assignment) => {
            const price = (deviceTypePrices[assignment.device_type] || [])
                .find((item) => String(item.id) === assignment.sale_amount_id);
            return total + (price ? Number(price.amount) : 0);
        }, 0);
        const firstAssignment = deviceAssignments[0] || {};
        setForm((current) => ({
            ...current,
            device_count: deviceCount,
            device_assignments: deviceAssignments,
            vehicle_number: deviceAssignments.map((assignment) => assignment.vehicle_number.trim()).join(','),
            vehicle_type: firstAssignment.vehicle_type || '',
            validity_months: firstAssignment.validity_months || '',
            device_type: firstAssignment.device_type || '',
            sale_amount_id: firstAssignment.sale_amount_id || '',
            amount: allPricesSelected ? totalAmount.toFixed(2) : ''
        }));
    };
    const hasCompleteDeviceAssignments = form.device_assignments.length === Number(form.device_count) &&
        form.device_assignments.length > 0 &&
        form.device_assignments.every((assignment) => (
            assignment.vehicle_number.trim() !== '' &&
            vehicleTypes.includes(assignment.vehicle_type) &&
            validities.some((validity) => String(validity.months) === assignment.validity_months) &&
            assignment.device_type !== '' &&
            (deviceTypePrices[assignment.device_type] || [])
                .some((price) => String(price.id) === assignment.sale_amount_id)
        ));

    useEffect(() => {
        loadData();
    }, [loadData]);

    useEffect(() => {
        const refresh = () => loadData();
        window.addEventListener('crm:lead-updated', refresh);
        return () => window.removeEventListener('crm:lead-updated', refresh);
    }, [loadData]);

    useEffect(() => {
        if (rejectedVehicleEdit || location.state?.rejectedVehicle || !selectedLead || !form.platform_id) return undefined;
        const username = form.username.trim();
        const mobile = String(form.customer_number || '').trim();
        if (!/^\d{10}$/.test(mobile)) return undefined;

        let active = true;
        const timer = setTimeout(async () => {
            setCustomerLookup({ ...emptyCustomerLookup, status: 'loading' });
            try {
                const response = await api.get('/crm_closures/customer_lookup.php', {
                    params: {
                        platform_id: form.platform_id,
                        username,
                        mobile_no: mobile
                    }
                });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to check existing customer details.');
                }
                if (!active) return;
                const data = response.data.data || {};
                const matchedUsername = String(data.username || '');
                if (matchedUsername && matchedUsername !== username) {
                    setForm((current) => (
                        current.platform_id === form.platform_id && current.username.trim() === username
                            ? { ...current, username: matchedUsername }
                            : current
                    ));
                }
                setCustomerLookup({
                    status: data.conflict ? 'conflict' : (data.customer_found ? 'matched' : 'idle'),
                    username: matchedUsername,
                    usernames: Array.isArray(data.usernames) ? data.usernames : [],
                    conflict: Boolean(data.conflict),
                    message: String(data.message || '')
                });
            } catch (err) {
                if (active) {
                    setCustomerLookup({
                        ...emptyCustomerLookup,
                        status: 'error',
                        message: err.response?.data?.message || err.message || 'Unable to check existing customer details.'
                    });
                }
            }
        }, 300);
        return () => {
            active = false;
            clearTimeout(timer);
        };
    }, [rejectedVehicleEdit, location.state, selectedLead, form.platform_id, form.username, form.customer_number]);

    useEffect(() => {
        const request = location.state?.rejectedVehicle;
        if (!request || !optionsLoaded) return undefined;
        let active = true;
        const loadRejectedVehicle = async () => {
            try {
                const response = await api.get('/crm_closures/rejected_vehicle_details.php', {
                    params: {
                        closure_id: Number(request.closureId),
                        device_sequence: Number(request.deviceSequence)
                    }
                });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to load the rejected vehicle.');
                }
                if (!active) return;
                const vehicle = response.data.data?.rejected_vehicle;
                if (!vehicle) throw new Error('Rejected vehicle details were not returned.');
                const matchingPrice = (deviceTypePrices[vehicle.device_type] || []).find((price) => (
                    (vehicle.sale_amount_id && String(price.id) === String(vehicle.sale_amount_id)) ||
                    Number(price.amount) === Number(vehicle.sale_amount)
                ));
                setRejectedVehicleEdit({
                    closureId: Number(vehicle.closure_id),
                    deviceSequence: Number(vehicle.device_sequence)
                });
                setSelectedLead({
                    id: Number(vehicle.lead_id),
                    lead_name: vehicle.lead_name,
                    mobile_no: vehicle.lead_mobile,
                    lead_status: 'Rejected vehicle correction'
                });
                setForm({
                    ...emptyForm,
                    platform_id: String(vehicle.platform_id || ''),
                    customer_number: vehicle.customer_number || '',
                    username: vehicle.username || '',
                    commitment_date: vehicle.commitment_date || '',
                    location: vehicle.location || '',
                    pincode: vehicle.pincode || '',
                    device_count: '1',
                    device_assignments: [{
                        vehicle_number: vehicle.vehicle_number || '',
                        vehicle_type: vehicle.vehicle_type || '',
                        validity_months: String(vehicle.validity_months || ''),
                        device_type: vehicle.device_type || '',
                        sale_amount_id: matchingPrice ? String(matchingPrice.id) : ''
                    }],
                    amount: matchingPrice ? Number(matchingPrice.amount).toFixed(2) : '',
                    amount_status: vehicle.amount_status || '',
                    amount_paid: vehicle.amount_paid ? String(vehicle.amount_paid) : '0'
                });
                setCustomerLookup(emptyCustomerLookup);
            } catch (err) {
                if (active) setError(err.response?.data?.message || err.message || 'Unable to load the rejected vehicle.');
            }
        };
        loadRejectedVehicle();
        return () => {
            active = false;
        };
    }, [location.state, optionsLoaded, deviceTypePrices]);

    useEffect(() => {
        const requestedLeadId = Number(location.state?.leadId || 0);
        if (location.state?.rejectedVehicle || !requestedLeadId || leads.length === 0) return;
        const lead = leads.find((item) => Number(item.id) === requestedLeadId);
        if (lead) {
            chooseLead(lead);
            navigate('/crm/lead-converter', { replace: true, state: null });
            return;
        }
        let active = true;
        const loadRequestedLead = async () => {
            try {
                const response = await api.get('/crm_closures/leads.php', {
                    params: { lead_id: requestedLeadId, page: 1, page_size: 1 }
                });
                if (!active) return;
                if (!response.data?.success) {
                    setError(response.data?.message || 'Unable to load the requested conversion-ready lead.');
                    return;
                }
                const requestedLead = response.data?.data?.leads?.[0];
                if (requestedLead) {
                    chooseLead(requestedLead);
                    navigate('/crm/lead-converter', { replace: true, state: null });
                }
            } catch (err) {
                if (active) setError(err.response?.data?.message || 'Unable to load the requested conversion-ready lead.');
            }
        };
        loadRequestedLead();
        return () => {
            active = false;
        };
    }, [leads, location.state, navigate, chooseLead]);

    const refreshData = () => {
        setLoading(true);
        setError('');
        loadData();
    };

    const submit = async (event) => {
        event.preventDefault();
        if (!selectedLead || saving || customerLookup.conflict || customerLookup.status === 'loading') return;
        const confirmed = await confirm({
            title: rejectedVehicleEdit ? 'Resubmit Corrected Vehicle' : 'Submit for Approval',
            message: rejectedVehicleEdit
                ? `Resubmit vehicle ${form.device_assignments[0]?.vehicle_number || ''} for Form Approval? Other vehicles in this installation will remain unchanged.`
                : `Submit the conversion form for ${selectedLead.lead_name} for approval?`,
            confirmLabel: rejectedVehicleEdit ? 'Resubmit Vehicle' : 'Submit for Approval',
            confirmClassName: 'btn-primary'
        });
        if (!confirmed) return;
        setSaving(true);
        setError('');
        setMessage('');
        try {
            const response = rejectedVehicleEdit
                ? await api.post('/crm_closures/resubmit_rejected_vehicle.php', {
                    closure_id: rejectedVehicleEdit.closureId,
                    device_sequence: rejectedVehicleEdit.deviceSequence,
                    device_assignment: {
                        vehicle_number: form.device_assignments[0].vehicle_number.trim().toUpperCase(),
                        vehicle_type: form.device_assignments[0].vehicle_type,
                        validity_months: Number(form.device_assignments[0].validity_months),
                        device_type: form.device_assignments[0].device_type,
                        sale_amount_id: Number(form.device_assignments[0].sale_amount_id)
                    }
                })
                : await api.post('/crm_closures/submit.php', {
                    ...form,
                    device_assignments: form.device_assignments.map((assignment) => ({
                        vehicle_number: assignment.vehicle_number.trim().toUpperCase(),
                        vehicle_type: assignment.vehicle_type,
                        validity_months: Number(assignment.validity_months),
                        device_type: assignment.device_type,
                        sale_amount_id: Number(assignment.sale_amount_id)
                    })),
                    lead_id: Number(selectedLead.id),
                    platform_id: Number(form.platform_id),
                    device_count: Number(form.device_count),
                    validity_months: Number(form.validity_months),
                    sale_amount_id: Number(form.sale_amount_id)
                });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to submit closure form.');
                return;
            }
            if (rejectedVehicleEdit) {
                navigate('/crm/reject-list', {
                    replace: true,
                    state: { message: response.data.message || 'Corrected vehicle resubmitted to Form Approval.' }
                });
                return;
            }
            setMessage(response.data.message || 'Closure submitted for approval.');
            setSelectedLead(null);
            await loadData();
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to submit closure form.');
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Lead Converter</h2>
                    <p className="page-subtitle">Submit conversion-ready leads for authorized approval.</p>
                </div>
                {!isRejectedVehicleMode && (
                    <button type="button" className="btn btn-outline" onClick={refreshData} disabled={loading}>
                        <RefreshCw size={16} /> Refresh
                    </button>
                )}
            </div>
            {message && <div className="alert alert-success" role="status">{message}</div>}
            {error && <div className="alert alert-danger" role="alert">{error}</div>}

            {!isRejectedVehicleMode && notifications.length > 0 && (
                <section className="card" aria-label="Closure decisions">
                    <h3>Notifications</h3>
                    {notifications.map((notification) => (
                        <div key={notification.id} className="alert alert-info">
                            <strong>{notification.title}</strong> — {notification.message}
                            <small style={{ display: 'block' }}>{formatDate(notification.created_at)}</small>
                            {notification.title === 'Installation verification rejected' && (
                                <a className="btn btn-outline" style={{ marginTop: '0.5rem' }} href="#returned-installation-verifications">
                                    Review returned installation
                                </a>
                            )}
                        </div>
                    ))}
                </section>
            )}

            {!isRejectedVehicleMode && (
                <InstallationVerificationCorrections
                    platforms={platforms}
                    vehicleTypes={vehicleTypes}
                    deviceTypes={deviceTypes}
                    onUpdated={loadData}
                />
            )}

            {isRejectedVehicleMode && !selectedLead ? (
                <section className="card closure-workflow-card">
                    <h3>Edit rejected vehicle</h3>
                    <p>{error ? 'Unable to open the rejected vehicle form.' : 'Loading the rejected vehicle details...'}</p>
                    <button type="button" className="btn btn-outline" onClick={() => navigate('/crm/reject-list')}>
                        Back to Reject List
                    </button>
                </section>
            ) : selectedLead ? (
                <section className="card closure-workflow-card" aria-label="Lead conversion form">
                    <div className="page-header">
                        <div>
                            <h3>{rejectedVehicleEdit
                                ? `Edit vehicle ${rejectedVehicleEdit.deviceSequence} for ${selectedLead.lead_name}`
                                : `Convert ${selectedLead.lead_name}`}</h3>
                            <p className="page-subtitle">{selectedLead.mobile_no} · {selectedLead.lead_status}</p>
                        </div>
                        <button
                            type="button"
                            className="btn btn-outline"
                            onClick={() => rejectedVehicleEdit ? navigate('/crm/reject-list') : setSelectedLead(null)}
                        >
                            {rejectedVehicleEdit ? 'Back to Reject List' : 'Back to leads'}
                        </button>
                    </div>
                    {rejectedVehicleEdit && (
                        <div className="alert alert-info">
                            Correct this vehicle and resubmit it for Form Approval. Other vehicles in this installation will not be changed.
                            <small style={{ display: 'block' }}>
                                Customer: {form.username || selectedLead.lead_name} · Mobile: {form.customer_number || selectedLead.mobile_no}
                            </small>
                            <small style={{ display: 'block' }}>
                                Location: {form.location || '—'} · Pincode: {form.pincode || '—'}
                            </small>
                        </div>
                    )}
                    {selectedLead.rejection_reason && (
                        <div className="alert alert-warning">
                            Previous submission was rejected: {selectedLead.rejection_reason}
                        </div>
                    )}
                    <form className="closure-workflow-form" onSubmit={submit}>
                        {!rejectedVehicleEdit && (
                            <>
                        <label className="form-group">
                            <span>Platform <b>*</b></span>
                            <select className="form-control" required value={form.platform_id} onChange={(event) => {
                                setCustomerLookup(emptyCustomerLookup);
                                setForm((old) => ({ ...old, platform_id: event.target.value }));
                            }}>
                                <option value="">Select active platform</option>
                                {platforms.map((platform) => <option key={platform.id} value={platform.id}>{platform.platform_name}</option>)}
                            </select>
                        </label>
                        <label className="form-group">
                            <span>Username <b>*</b></span>
                            <input className="form-control" required maxLength="100" pattern="[A-Za-z0-9._-]+" value={form.username} onChange={(event) => {
                                setCustomerLookup(emptyCustomerLookup);
                                setForm((old) => ({ ...old, username: event.target.value }));
                            }} />
                            {customerLookup.usernames.length > 0 && (
                                <>
                                    <small>Existing usernames for this mobile number (or enter a new username):</small>
                                    <select
                                        className="form-control"
                                        value={customerLookup.usernames.some((name) => name.toLowerCase() === form.username.trim().toLowerCase())
                                            ? form.username
                                            : ''}
                                        onChange={(event) => {
                                            setCustomerLookup({ ...emptyCustomerLookup, status: 'loading' });
                                            setForm((old) => ({ ...old, username: event.target.value }));
                                        }}
                                    >
                                        <option value="">Select matching username</option>
                                        {customerLookup.usernames.map((name) => <option key={name} value={name}>{name}</option>)}
                                    </select>
                                </>
                            )}
                            {customerLookup.status === 'loading' && <small role="status">Checking this platform's customer records...</small>}
                            {customerLookup.message && (
                                <small
                                    role={customerLookup.conflict || customerLookup.status === 'error' ? 'alert' : 'status'}
                                    className={customerLookup.conflict || customerLookup.status === 'error'
                                        ? 'closure-customer-lookup-error'
                                        : 'closure-customer-lookup-message'}
                                >
                                    {customerLookup.message}
                                </small>
                            )}
                        </label>
                        <label className="form-group">
                            <span>Customer Mobile Number <b>*</b></span>
                            <input
                                className="form-control"
                                type="tel"
                                required
                                inputMode="numeric"
                                pattern="[0-9]{10}"
                                maxLength="10"
                                value={form.customer_number}
                                onChange={(event) => {
                                    setCustomerLookup(emptyCustomerLookup);
                                    setForm((old) => ({
                                        ...old,
                                        customer_number: event.target.value.replace(/\D/g, '').slice(0, 10)
                                    }));
                                }}
                            />
                        </label>
                            </>
                        )}
                        {!rejectedVehicleEdit && (
                        <label className="form-group">
                            <span>Device Count <b>*</b></span>
                            <input
                                className="form-control"
                                type="number"
                                min="1"
                                max="65535"
                                step="1"
                                required
                                value={form.device_count}
                                onChange={(event) => {
                                    const deviceCount = event.target.value;
                                    const nextLength = Math.max(0, Math.min(65535, Number(deviceCount) || 0));
                                    const assignments = form.device_assignments.slice(0, nextLength);
                                    while (assignments.length < nextLength) {
                                        assignments.push({ vehicle_number: '', vehicle_type: '', validity_months: '', device_type: '', sale_amount_id: '' });
                                    }
                                    updateDeviceAssignments(assignments, deviceCount);
                                }}
                            />
                        </label>
                        )}
                        <div className="form-group closure-device-assignments">
                            <span>{rejectedVehicleEdit ? 'Rejected Vehicle Correction' : 'Vehicle and Device Assignment'} <b>*</b></span>
                            <div className="table-container">
                                <table>
                                    <thead><tr><th>Vehicle Type</th><th>Validity</th><th>Vehicle Number</th><th>Device Type / Model</th><th>Unit Sale Amount</th></tr></thead>
                                    <tbody>
                                        {form.device_assignments.map((assignment, index) => (
                                            <tr key={index}>
                                                <td>
                                                    <select
                                                        className="form-control"
                                                        required
                                                        value={assignment.vehicle_type}
                                                        aria-label={`Vehicle type for vehicle ${index + 1}`}
                                                        onChange={(event) => updateDeviceAssignments(form.device_assignments.map((item, itemIndex) => (
                                                            itemIndex === index
                                                                ? { ...item, vehicle_type: event.target.value }
                                                                : item
                                                        )), form.device_count)}
                                                    >
                                                        <option value="">Select vehicle type</option>
                                                        {vehicleTypes.map((type) => <option key={type} value={type}>{type}</option>)}
                                                    </select>
                                                </td>
                                                <td>
                                                    <select
                                                        className="form-control"
                                                        required
                                                        value={assignment.validity_months}
                                                        aria-label={`Validity for vehicle ${index + 1}`}
                                                        onChange={(event) => updateDeviceAssignments(form.device_assignments.map((item, itemIndex) => (
                                                            itemIndex === index
                                                                ? { ...item, validity_months: event.target.value }
                                                                : item
                                                        )), form.device_count)}
                                                    >
                                                        <option value="">Select validity</option>
                                                        {validities.map((validity) => (
                                                            <option key={validity.id} value={validity.months}>{validity.months} Months</option>
                                                        ))}
                                                    </select>
                                                </td>
                                                <td>
                                                    <input
                                                        className="form-control"
                                                        required
                                                        maxLength="10"
                                                        value={assignment.vehicle_number}
                                                        aria-label={`Vehicle number ${index + 1}`}
                                                        onChange={(event) => updateDeviceAssignments(form.device_assignments.map((item, itemIndex) => (
                                                            itemIndex === index
                                                                ? { ...item, vehicle_number: event.target.value.toUpperCase() }
                                                                : item
                                                        )), form.device_count)}
                                                    />
                                                </td>
                                                <td>
                                                    <select
                                                        className="form-control"
                                                        required
                                                        value={assignment.device_type}
                                                        aria-label={`Device type or model for vehicle ${index + 1}`}
                                                        onChange={(event) => updateDeviceAssignments(form.device_assignments.map((item, itemIndex) => (
                                                            itemIndex === index
                                                                ? {
                                                                    ...item,
                                                                    device_type: event.target.value,
                                                                    sale_amount_id: (deviceTypePrices[event.target.value] || []).length === 1
                                                                        ? String(deviceTypePrices[event.target.value][0].id)
                                                                        : ''
                                                                }
                                                                : item
                                                        )), form.device_count)}
                                                    >
                                                        <option value="">Select device model</option>
                                                        {deviceTypes.map((type) => <option key={type} value={type}>{type}</option>)}
                                                    </select>
                                                </td>
                                                <td>
                                                    <select
                                                        className="form-control"
                                                        required
                                                        disabled={!assignment.device_type || (deviceTypePrices[assignment.device_type] || []).length === 0}
                                                        value={assignment.sale_amount_id}
                                                        aria-label={`Sale amount for vehicle ${index + 1}`}
                                                        onChange={(event) => updateDeviceAssignments(form.device_assignments.map((item, itemIndex) => (
                                                            itemIndex === index
                                                                ? { ...item, sale_amount_id: event.target.value }
                                                                : item
                                                        )), form.device_count)}
                                                    >
                                                        <option value="">Select unit amount</option>
                                                        {(deviceTypePrices[assignment.device_type] || []).map((price) => (
                                                            <option key={price.id} value={String(price.id)}>{formatSaleAmount(price.amount)}</option>
                                                        ))}
                                                    </select>
                                                    {assignment.device_type && (deviceTypePrices[assignment.device_type] || []).length === 0 && (
                                                        <small>No active preset prices are mapped to this device type.</small>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <small>{rejectedVehicleEdit
                                ? 'Update this vehicle only. Other vehicle assignments will remain unchanged.'
                                : 'Select a device model and its unit price for each vehicle. The total is calculated from all rows.'}</small>
                            {validities.length === 0 && <small>No active SIM validities are configured in Master Settings.</small>}
                        </div>
                        {!rejectedVehicleEdit && (
                            <>
                        <label className="form-group">
                            <span>Commitment Date <b>*</b></span>
                            <input className="form-control" type="date" required value={form.commitment_date} onChange={(event) => setForm((old) => ({ ...old, commitment_date: event.target.value }))} />
                        </label>
                        <label className="form-group">
                            <span>Location <b>*</b></span>
                            <input className="form-control" required maxLength="150" value={form.location} onChange={(event) => setForm((old) => ({ ...old, location: event.target.value }))} />
                        </label>
                        <label className="form-group">
                            <span>Pincode <b>*</b></span>
                            <input className="form-control" required inputMode="numeric" pattern="[0-9]{6}" maxLength="6" value={form.pincode} onChange={(event) => setForm((old) => ({ ...old, pincode: event.target.value }))} />
                        </label>
                            </>
                        )}
                        <label className="form-group">
                            <span>{rejectedVehicleEdit ? 'Corrected Vehicle Unit Amount' : 'Total Sale Amount'}</span>
                            <input className="form-control" readOnly value={form.amount ? formatSaleAmount(form.amount) : ''} placeholder="Select each vehicle's model and amount" />
                        </label>
                        {!rejectedVehicleEdit && (
                            <>
                        <label className="form-group">
                            <span>Amount Status <b>*</b></span>
                            <select
                                className="form-control"
                                required
                                value={form.amount_status}
                                onChange={(event) => {
                                    const amountStatus = event.target.value;
                                    setForm((old) => ({
                                        ...old,
                                        amount_status: amountStatus,
                                        amount_paid: amountStatus === 'Paid'
                                            ? old.amount
                                            : amountStatus === 'Not Paid'
                                                ? '0'
                                                : old.amount_paid
                                    }));
                                }}
                            >
                                <option value="">Select payment status</option>
                                <option value="Paid">Paid</option>
                                <option value="Not Paid">Not Paid</option>
                                <option value="Partially Paid">Partially Paid</option>
                            </select>
                        </label>
                        {form.amount_status === 'Partially Paid' && (
                            <label className="form-group">
                                <span>Amount Paid <b>*</b></span>
                                <input
                                    className="form-control"
                                    type="number"
                                    min="0.01"
                                    max={form.amount || undefined}
                                    step="0.01"
                                    required
                                    value={form.amount_paid}
                                    onChange={(event) => setForm((old) => ({
                                        ...old,
                                        amount_paid: event.target.value
                                    }))}
                                />
                            </label>
                        )}
                            </>
                        )}
                        <div className="form-actions">
                            <button
                                type="button"
                                className="btn btn-outline"
                                onClick={() => rejectedVehicleEdit ? navigate('/crm/reject-list') : setSelectedLead(null)}
                            >
                                Cancel
                            </button>
                            <button type="submit" className="btn btn-primary" disabled={saving || customerLookup.conflict || customerLookup.status === 'loading' || (!rejectedVehicleEdit && platforms.length === 0) || !hasCompleteDeviceAssignments}>
                                <Check size={16} /> {saving
                                    ? 'Submitting...'
                                    : rejectedVehicleEdit
                                        ? 'Resubmit to Form Approval'
                                        : 'Submit for Approval'}
                            </button>
                        </div>
                    </form>
                </section>
            ) : (
                <section className="card closure-workflow-card">
                    <h3>Conversion-Ready Leads</h3>
                    <div className="table-container">
                        <table className="table closure-workflow-table">
                            <thead>
                                <tr><th>Lead</th><th>Mobile</th><th>Campaign</th><th>Status</th><th>Assigned Employee</th><th>Created</th><th>Action</th></tr>
                            </thead>
                            <tbody>
                                {loading ? (
                                    <tr><td colSpan="7">Loading leads...</td></tr>
                                ) : paginatedItems.length === 0 ? (
                                    <tr><td colSpan="7">No conversion-ready leads are available in your authorized scope.</td></tr>
                                ) : paginatedItems.map((lead) => (
                                    <tr key={lead.id}>
                                        <td>{lead.lead_name}</td>
                                        <td>{lead.mobile_no}</td>
                                        <td>{lead.campaign_name || '—'}</td>
                                        <td>{lead.lead_status}</td>
                                        <td>{lead.assigned_employee || 'Unassigned'}</td>
                                        <td>{formatDate(lead.created_at)}</td>
                                        <td><button type="button" className="btn btn-outline" onClick={() => chooseLead(lead)}>Convert Lead</button></td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <Pagination
                        currentPage={page}
                        pageSize={pageSize}
                        totalItems={totalItems}
                        onPageChange={setPage}
                        onPageSizeChange={setPageSize}
                        itemName="leads"
                    />
                </section>
            )}
            {confirmationDialog}
        </div>
    );
};

export default LeadConverterPage;
