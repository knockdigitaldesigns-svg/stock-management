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
    const [selectedLead, setSelectedLead] = useState(null);
    const [form, setForm] = useState(emptyForm);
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
        } catch (err) {
            setError(err.response?.data?.message || err.message || 'Unable to load lead converter data.');
        } finally {
            setLoading(false);
        }
    }, [page, pageSize, setTotalItems]);

    const chooseLead = useCallback((lead) => {
        const prices = deviceTypePrices[lead.device_type] || [];
        const deviceCount = Math.max(1, Number(lead.device_count) || 1);
        const existingUnitAmount = Math.round((Number(lead.amount) / deviceCount) * 100) / 100;
        const matchingPrice = prices.find(
            (price) => Number(price.amount) === existingUnitAmount
        );
        const selectedPrice = matchingPrice || (prices.length === 1 ? prices[0] : null);
        setSelectedLead(lead);
        setForm({
            ...emptyForm,
            platform_id: lead.platform_id ? String(lead.platform_id) : '',
            customer_number: lead.customer_number || '',
            username: lead.username || '',
            vehicle_type: lead.vehicle_type || '',
            vehicle_number: lead.vehicle_number || '',
            commitment_date: lead.commitment_date || '',
            location: lead.closure_location || lead.location || '',
            pincode: lead.closure_pincode || lead.pincode || '',
            device_type: lead.device_type || '',
            device_count: String(deviceCount),
            validity_months: lead.validity_months ? String(lead.validity_months) : '',
            sale_amount_id: selectedPrice ? String(selectedPrice.id) : '',
            amount: selectedPrice ? String(Number(selectedPrice.amount) * deviceCount) : '',
            amount_status: lead.amount_status || '',
            amount_paid: lead.amount_paid ? String(lead.amount_paid) : ''
        });
        setCustomerLookup(emptyCustomerLookup);
        setMessage('');
        setError('');
    }, [deviceTypePrices]);

    useEffect(() => {
        loadData();
    }, [loadData]);

    useEffect(() => {
        const refresh = () => loadData();
        window.addEventListener('crm:lead-updated', refresh);
        return () => window.removeEventListener('crm:lead-updated', refresh);
    }, [loadData]);

    useEffect(() => {
        if (!selectedLead || !form.platform_id) return undefined;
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
    }, [selectedLead, form.platform_id, form.username, form.customer_number]);

    useEffect(() => {
        const requestedLeadId = Number(location.state?.leadId || 0);
        if (!requestedLeadId || leads.length === 0) return;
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
            title: 'Submit for Approval',
            message: `Submit the conversion form for ${selectedLead.lead_name} for approval?`,
            confirmLabel: 'Submit for Approval',
            confirmClassName: 'btn-primary'
        });
        if (!confirmed) return;
        setSaving(true);
        setError('');
        setMessage('');
        try {
            const response = await api.post('/crm_closures/submit.php', {
                ...form,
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
                <button type="button" className="btn btn-outline" onClick={refreshData} disabled={loading}>
                    <RefreshCw size={16} /> Refresh
                </button>
            </div>
            {message && <div className="alert alert-success" role="status">{message}</div>}
            {error && <div className="alert alert-danger" role="alert">{error}</div>}

            {notifications.length > 0 && (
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

            <InstallationVerificationCorrections
                platforms={platforms}
                vehicleTypes={vehicleTypes}
                deviceTypes={deviceTypes}
                onUpdated={loadData}
            />

            {selectedLead ? (
                <section className="card closure-workflow-card" aria-label="Lead conversion form">
                    <div className="page-header">
                        <div>
                            <h3>Convert {selectedLead.lead_name}</h3>
                            <p className="page-subtitle">{selectedLead.mobile_no} · {selectedLead.lead_status}</p>
                        </div>
                        <button type="button" className="btn btn-outline" onClick={() => setSelectedLead(null)}>Back to leads</button>
                    </div>
                    {selectedLead.rejection_reason && (
                        <div className="alert alert-warning">
                            Previous submission was rejected: {selectedLead.rejection_reason}
                        </div>
                    )}
                    <form className="closure-workflow-form" onSubmit={submit}>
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
                        <label className="form-group">
                            <span>Vehicle Type <b>*</b></span>
                            <select className="form-control" required value={form.vehicle_type} onChange={(event) => setForm((old) => ({ ...old, vehicle_type: event.target.value }))}>
                                <option value="">Select vehicle type</option>
                                {vehicleTypes.map((type) => <option key={type} value={type}>{type}</option>)}
                            </select>
                        </label>
                        <label className="form-group">
                            <span>Vehicle Number{Number(form.device_count) > 1 ? 's (comma-separated in device order)' : ''} <b>*</b></span>
                            <input
                                className="form-control"
                                required
                                maxLength={Math.min(65535, Number(form.device_count) > 1
                                    ? Math.max(10, Number(form.device_count) * 11 - 1)
                                    : 10)}
                                value={form.vehicle_number}
                                onChange={(event) => setForm((old) => ({ ...old, vehicle_number: event.target.value.toUpperCase() }))}
                                placeholder={Number(form.device_count) > 1 ? 'Example: TN83HD7365, TN92CJ3728' : ''}
                            />
                        </label>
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
                        <label className="form-group">
                            <span>Device Type <b>*</b></span>
                            <select className="form-control" required value={form.device_type} onChange={(event) => {
                                const deviceType = event.target.value;
                                const prices = deviceTypePrices[deviceType] || [];
                                const selectedPrice = prices.length === 1 ? prices[0] : null;
                                const deviceCount = Math.max(1, Number(form.device_count) || 1);
                                setForm((old) => ({
                                    ...old,
                                    device_type: deviceType,
                                    sale_amount_id: selectedPrice ? String(selectedPrice.id) : '',
                                    amount: selectedPrice
                                        ? String(Number(selectedPrice.amount) * deviceCount)
                                        : ''
                                }));
                            }}>
                                <option value="">Select device type</option>
                                {deviceTypes.map((type) => <option key={type} value={type}>{type}</option>)}
                            </select>
                        </label>
                        <label className="form-group">
                            <span>SIM Validity (Months) <b>*</b></span>
                            <select
                                className="form-control"
                                required
                                value={form.validity_months}
                                onChange={(event) => setForm((old) => ({ ...old, validity_months: event.target.value }))}
                            >
                                <option value="">Select validity</option>
                                {validities.map((validity) => (
                                    <option key={validity.id} value={validity.months}>{validity.months} Months</option>
                                ))}
                            </select>
                            {validities.length === 0 && <small>No active SIM validities are configured in Master Settings.</small>}
                        </label>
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
                                    const selectedPrice = (deviceTypePrices[form.device_type] || [])
                                        .find((price) => String(price.id) === form.sale_amount_id);
                                    setForm((old) => ({
                                        ...old,
                                        device_count: deviceCount,
                                        amount: selectedPrice && Number(deviceCount) > 0
                                            ? String(Number(selectedPrice.amount) * Number(deviceCount))
                                            : ''
                                    }));
                                }}
                            />
                        </label>
                        <label className="form-group">
                            <span>Total Sale Amount <b>*</b></span>
                            <select
                                className="form-control"
                                required
                                disabled={!form.device_type || (deviceTypePrices[form.device_type] || []).length === 0}
                                value={form.sale_amount_id}
                                onChange={(event) => {
                                    const selectedPrice = (deviceTypePrices[form.device_type] || [])
                                        .find((price) => String(price.id) === event.target.value);
                                    setForm((old) => ({
                                        ...old,
                                        sale_amount_id: selectedPrice ? String(selectedPrice.id) : '',
                                        amount: selectedPrice
                                            ? String(Number(selectedPrice.amount) * Math.max(1, Number(old.device_count) || 1))
                                            : ''
                                    }));
                                }}
                            >
                                <option value="">
                                    {form.device_type ? 'Select preset amount' : 'Select device type first'}
                                </option>
                                {(deviceTypePrices[form.device_type] || []).map((price) => (
                                    <option key={price.id} value={String(price.id)}>
                                        {formatSaleAmount(price.amount)} per device
                                        {Number(form.device_count) > 1
                                            ? ` — total ${formatSaleAmount(Number(price.amount) * Number(form.device_count))}`
                                            : ''}
                                    </option>
                                ))}
                            </select>
                            {form.device_type && (deviceTypePrices[form.device_type] || []).length === 0 && (
                                <small>No active preset prices are mapped to this device type. Configure them in Sale Amounts.</small>
                            )}
                        </label>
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
                        <div className="form-actions">
                            <button type="button" className="btn btn-outline" onClick={() => setSelectedLead(null)}>Cancel</button>
                            <button type="submit" className="btn btn-primary" disabled={saving || customerLookup.conflict || customerLookup.status === 'loading' || platforms.length === 0 || !form.sale_amount_id}>
                                <Check size={16} /> {saving ? 'Submitting...' : 'Submit for Approval'}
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
