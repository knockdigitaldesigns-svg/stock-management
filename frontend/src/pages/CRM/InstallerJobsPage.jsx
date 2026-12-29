import { useCallback, useEffect, useRef, useState } from 'react';
import { ChevronDown, ChevronUp, RefreshCw } from 'lucide-react';
import api from '../../services/api';
import Pagination from '../../components/Pagination/Pagination';
import SearchableDropdown from '../../components/SearchableDropdown/SearchableDropdown';
import usePagination from '../../hooks/usePagination';
import { formatDate, formatDateTime } from '../../utils/date';
import './ClosureWorkflowPages.css';

const isPrimarySimOptional = (deviceType) =>
    String(deviceType ?? '').trim().toLowerCase() === 'bharat101 - ais 140';

const getPaymentStatus = (amountPaid, totalAmount) => {
    const paid = Number(amountPaid) || 0;
    const total = Number(totalAmount) || 0;

    if (paid <= 0) return 'Not Paid';
    if (total > 0 && paid >= total) return 'Paid';
    return 'Partially Paid';
};

const getInstallationStatusLabel = (status) => {
    if (status === 'Approved') return 'Assigned / Not Started';
    if (status === 'Installation In Progress') return 'Started';
    if (status === 'Installation Completed' || status === 'Customer Handoff Completed') return 'Completed';
    return status || 'Unknown';
};

const formatValidityMonths = (...values) => {
    const value = values.find((candidate) =>
        candidate !== null && candidate !== undefined && String(candidate).trim() !== ''
    );
    const months = Number(value);
    return Number.isInteger(months) && months > 0 ? `${months} months` : 'Not available';
};

const InstallerJobsPage = () => {
    const [jobs, setJobs] = useState([]);
    const [isSuperAdmin, setIsSuperAdmin] = useState(false);
    const [vehicleTypes, setVehicleTypes] = useState([]);
    const [deviceTypes, setDeviceTypes] = useState([]);
    const [paymentModes, setPaymentModes] = useState([]);
    const [completionForms, setCompletionForms] = useState({});
    const [customerLookups, setCustomerLookups] = useState({});
    const customerLookupTimers = useRef({});
    const customerLookupRequests = useRef({});
    const [inventoryChecks, setInventoryChecks] = useState({});
    const inventoryCheckRequests = useRef({});
    const [sameUsernameByClosure, setSameUsernameByClosure] = useState({});
    const [collapsedJobs, setCollapsedJobs] = useState({});
    const [collapsedDevices, setCollapsedDevices] = useState({});
    const [technicianNotes, setTechnicianNotes] = useState({});
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const [savingClosureId, setSavingClosureId] = useState(null);
    const lastLoadedPage = useRef('');
    const {
        page,
        setPage,
        pageSize,
        setPageSize,
        setTotalItems,
        totalItems,
        paginatedItems
    } = usePagination(jobs, 10, [], true);

    const lookupCustomerUsernames = useCallback((job, formKey, username, mobile) => {
        const key = String(formKey);
        const requestId = (customerLookupRequests.current[key] || 0) + 1;
        customerLookupRequests.current[key] = requestId;
        if (customerLookupTimers.current[key]) {
            clearTimeout(customerLookupTimers.current[key]);
            delete customerLookupTimers.current[key];
        }
        const mobileValue = String(mobile || '').trim();
        if (!job.platform_id || !/^\d{10}$/.test(mobileValue)) {
            setCustomerLookups((current) => ({
                ...current,
                [key]: { status: 'idle', usernames: [], conflict: false, message: '' }
            }));
            return;
        }
        setCustomerLookups((current) => ({
            ...current,
            [key]: { status: 'loading', usernames: [], conflict: false, message: '' }
        }));
        customerLookupTimers.current[key] = setTimeout(async () => {
            try {
                const response = await api.get('/crm_closures/customer_lookup.php', {
                    params: {
                        closure_id: Number(job.closure_id),
                        platform_id: job.platform_id,
                        username: String(username || '').trim(),
                        mobile_no: mobileValue
                    }
                });
                if (customerLookupRequests.current[key] !== requestId) return;
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to check usernames for this mobile number.');
                }
                const data = response.data.data || {};
                const matchedUsername = String(data.username || '');
                if (matchedUsername && !data.conflict) {
                    setCompletionForms((current) => ({
                        ...current,
                        [key]: { ...(current[key] || {}), username: matchedUsername }
                    }));
                }
                setCustomerLookups((current) => ({
                    ...current,
                    [key]: {
                        status: data.conflict ? 'conflict' : (data.customer_found ? 'matched' : 'idle'),
                        usernames: Array.isArray(data.usernames) ? data.usernames : [],
                        conflict: Boolean(data.conflict),
                        message: String(data.message || '')
                    }
                }));
            } catch (err) {
                if (customerLookupRequests.current[key] === requestId) {
                    setCustomerLookups((current) => ({
                        ...current,
                        [key]: {
                            status: 'error',
                            usernames: [],
                            conflict: false,
                            message: err.response?.data?.message || err.message || 'Unable to check usernames for this mobile number.'
                        }
                    }));
                }
            }
        }, 300);
    }, []);

    const loadJobs = useCallback(async () => {
        try {
            const response = await api.get('/crm_closures/jobs.php', {
                params: { page, page_size: pageSize }
            });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to load assigned installations.');
                return;
            }
            const data = response.data.data || {};
            const loadedJobs = data.jobs || [];
            setJobs(loadedJobs);
            loadedJobs
                .filter((job) => job.submission_status === 'Installation In Progress')
                .forEach((job) => {
                    const devices = job.devices || [];
                    const deviceUsernames = new Set(devices.map((device) => device.customer_username).filter(Boolean));
                    const shareUsername = deviceUsernames.size <= 1;
                    if (Number(job.device_count) > 1 && shareUsername) {
                        const firstDevice = devices.find((device) => device.customer_primary_mobile_no);
                        lookupCustomerUsernames(
                            job,
                            `${job.closure_id}:shared`,
                            devices.find((device) => device.customer_username)?.customer_username || job.customer_name || job.username || '',
                            firstDevice?.customer_primary_mobile_no || job.primary_mobile_no || ''
                        );
                        return;
                    }
                    devices.forEach((device) => {
                        lookupCustomerUsernames(
                            job,
                            `${job.closure_id}:${device.device_sequence}`,
                            device.customer_username || job.customer_name || job.username || '',
                            device.customer_primary_mobile_no || job.primary_mobile_no || ''
                        );
                    });
                });
            setIsSuperAdmin(Boolean(data.is_superadmin));
            setVehicleTypes(data.vehicle_types || []);
            setDeviceTypes(data.device_types || []);
            setPaymentModes(data.payment_modes || []);
            setTotalItems(Number(data.pagination?.total || 0));
            setError('');
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to load assigned installations.');
        } finally {
            setLoading(false);
        }
    }, [lookupCustomerUsernames, page, pageSize, setTotalItems]);

    useEffect(() => {
        const pageKey = `${page}:${pageSize}`;
        if (lastLoadedPage.current === pageKey) return;
        lastLoadedPage.current = pageKey;
        loadJobs();
    }, [loadJobs, page, pageSize]);

    useEffect(() => () => {
        Object.values(customerLookupTimers.current).forEach(clearTimeout);
    }, []);

    const startInstallation = async (job) => {
        setSavingClosureId(job.closure_id);
        setError('');
        setMessage('');
        try {
            const response = await api.post('/crm_closures/complete.php', {
                closure_id: Number(job.closure_id),
                action: 'start'
            });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to start installation.');
                return;
            }
            setMessage(response.data.message);
            await loadJobs();
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to start installation.');
        } finally {
            setSavingClosureId(null);
        }
    };

    const submitTechnicianAction = async (job, device, action) => {
        const deviceKey = `${job.closure_id}:${device.device_sequence}`;
        const note = String(technicianNotes[deviceKey] || '').trim();
        if (!note) {
            setError(action === 'reject_assignment'
                ? 'Enter a technician note before rejecting the assignment.'
                : 'Enter a technician note before sending.');
            return;
        }
        if (action === 'reject_assignment') {
            const confirmed = window.confirm(
                `Reject this vehicle only?\n\n${note}\n\nOther vehicles in this installation will remain assigned.`
            );
            if (!confirmed) return;
        }
        setSavingClosureId(job.closure_id);
        setError('');
        setMessage('');
        try {
            const response = await api.post('/crm_closures/complete.php', {
                closure_id: Number(job.closure_id),
                device_sequence: Number(device.device_sequence || 1),
                action,
                technician_rejection_note: note
            });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to send technician rejection.');
                return;
            }
            setMessage(response.data.message);
            setTechnicianNotes((current) => {
                const updated = { ...current };
                delete updated[deviceKey];
                return updated;
            });
            await loadJobs();
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to send technician rejection.');
        } finally {
            setSavingClosureId(null);
        }
    };

    const updateCompletionField = (formKey, field, value) => {
        if (['imei_no', 'sim_no_1', 'sim_no_2'].includes(field)) {
            const checkKey = `${formKey}:${field}`;
            inventoryCheckRequests.current[checkKey] = (inventoryCheckRequests.current[checkKey] || 0) + 1;
            setInventoryChecks((current) => ({ ...current, [checkKey]: null }));
        }
        setCompletionForms((current) => ({
            ...current,
            [formKey]: {
                ...(current[formKey] || {}),
                [field]: value
            }
        }));
    };

    const checkInventoryAsset = async (job, device, formKey, field, assetType, assetNumber, deviceType) => {
        const checkKey = `${formKey}:${field}`;
        const value = String(assetNumber || '').trim();
        const isValidNumber = assetType === 'device'
            ? /^\d{15}$/.test(value)
            : /^\d{10}$|^\d{13}$/.test(value);
        const requestId = (inventoryCheckRequests.current[checkKey] || 0) + 1;
        inventoryCheckRequests.current[checkKey] = requestId;

        if (!value) {
            setInventoryChecks((current) => ({ ...current, [checkKey]: null }));
            return;
        }
        if (!isValidNumber) {
            setInventoryChecks((current) => ({
                ...current,
                [checkKey]: {
                    value,
                    valid: false,
                    message: assetType === 'device'
                        ? 'Enter a valid 15-digit IMEI to check allocation.'
                        : 'Enter a valid 10- or 13-digit SIM number to check allocation.'
                }
            }));
            return;
        }

        setInventoryChecks((current) => ({
            ...current,
            [checkKey]: { value, checking: true, message: 'Checking stock allocation...' }
        }));
        try {
            const response = await api.post('/crm_closures/check_installation_asset.php', {
                closure_id: Number(job.closure_id),
                device_sequence: Number(device.device_sequence || 1),
                asset_type: assetType,
                asset_number: value,
                device_type: deviceType
            });
            if (inventoryCheckRequests.current[checkKey] !== requestId) return;
            if (!response.data?.success) {
                setInventoryChecks((current) => ({
                    ...current,
                    [checkKey]: {
                        value,
                        valid: false,
                        message: response.data?.message || 'This stock is not allocated to you.'
                    }
                }));
                return;
            }
            setInventoryChecks((current) => ({
                ...current,
                [checkKey]: {
                    value,
                    valid: true,
                    message: response.data.message || 'Available and allocated to you.'
                }
            }));
        } catch (err) {
            if (inventoryCheckRequests.current[checkKey] !== requestId) return;
            setInventoryChecks((current) => ({
                ...current,
                [checkKey]: {
                    value,
                    valid: false,
                    message: err.response?.data?.message || 'Unable to verify this stock allocation.'
                }
            }));
        }
    };

    const renderInventoryCheck = (formKey, field, value) => {
        const result = inventoryChecks[`${formKey}:${field}`];
        if (!result || result.value !== String(value || '').trim()) return null;
        return (
            <small
                className={`closure-inventory-check ${result.checking ? 'checking' : result.valid ? 'valid' : 'invalid'}`}
                role="status"
            >
                {result.message}
            </small>
        );
    };

    const renderInventoryDropdown = (job, device, formKey, field, assetType, deviceType, excludeValues = []) => {
        const form = completionForms[formKey] || {};
        const selectedValue = form[field] || '';
        const excluded = new Set(excludeValues.filter(Boolean).map((value) => String(value)));
        const options = assetType === 'device'
            ? (device.available_devices || job.available_devices || [])
                .filter((item) => !deviceType || item.device_type === deviceType)
                .filter((item) => String(item.imei_no) !== selectedValue)
                .filter((item) => !excluded.has(String(item.imei_no)))
                .map((item) => ({
                    value: item.imei_no,
                    label: `${item.imei_no}${item.device_type ? ` · ${item.device_type}` : ''}`
                }))
            : (device.available_sims || job.available_sims || [])
                .filter((item) => String(item.sim_no) !== selectedValue)
                .filter((item) => !excluded.has(String(item.sim_no)))
                .map((item) => ({
                    value: item.sim_no,
                    label: item.sim_no
                }));
        if (selectedValue) {
            options.unshift({ value: selectedValue, label: selectedValue });
        }
        return (
            <>
                <SearchableDropdown
                    options={options}
                    value={selectedValue}
                    placeholder={assetType === 'device' ? 'Search allocated IMEI' : 'Search allocated SIM number'}
                    aria-label={field === 'imei_no' ? 'Available device IMEI' : `Available ${field === 'sim_no_1' ? 'primary' : 'secondary'} SIM`}
                    onChange={(value) => {
                        updateCompletionField(formKey, field, value);
                        if (value) {
                            checkInventoryAsset(job, device, formKey, field, assetType, value, deviceType);
                        }
                    }}
                />
                {renderInventoryCheck(formKey, field, selectedValue)}
            </>
        );
    };

    const defaultSameUsername = (job) => {
        const usernames = new Set((job.devices || [])
            .map((device) => device.customer_username)
            .filter(Boolean));
        return usernames.size <= 1;
    };

    const renderPaymentFields = (formKey, saleAmount) => {
        const form = completionForms[formKey] || {};
        const totalAmount = form.total_amount ?? saleAmount ?? '';
        const amountPaid = form.amount_paid ?? '0';
        const paymentStatus = getPaymentStatus(amountPaid, totalAmount);
        const paymentMode = form.payment_mode ?? '';
        return (
            <>
                <label>Total Sale Amount
                    <input className="form-control" type="number" readOnly value={saleAmount ?? ''} />
                </label>
                <label>Total Amount
                    <input className="form-control" type="number" min="0.01" step="0.01" required readOnly value={totalAmount} />
                </label>
                <label>Amount Paid
                    <input className="form-control" type="number" min="0" max={totalAmount || undefined} step="0.01" required value={amountPaid} onChange={(event) => updateCompletionField(formKey, 'amount_paid', event.target.value)} />
                </label>
                <label>Payment Status
                    <input className="form-control" value={paymentStatus} readOnly />
                </label>
                <label>Payment Method
                    <select className="form-control" required={Number(amountPaid) > 0} value={paymentMode} onChange={(event) => {
                        updateCompletionField(formKey, 'payment_mode', event.target.value);
                        if (event.target.value === 'Cash') {
                            updateCompletionField(formKey, 'transaction_id', '');
                        }
                    }}>
                        <option value="">Select payment method</option>
                        {paymentModes.map((mode) => <option key={mode} value={mode}>{mode}</option>)}
                    </select>
                </label>
                <label>Transaction ID
                    <input className="form-control" inputMode="numeric" maxLength="6" pattern="[0-9]{6}" required={Number(amountPaid) > 0 && paymentMode !== 'Cash'} disabled={paymentMode === 'Cash'} value={form.transaction_id || ''} onChange={(event) => updateCompletionField(formKey, 'transaction_id', event.target.value.replace(/\D/g, '').slice(0, 6))} />
                </label>
            </>
        );
    };

    const renderCustomerLookup = (job, formKey, username, mobile) => {
        const lookup = customerLookups[formKey] || {};
        const selectedUsername = lookup.usernames?.some(
            (name) => name.toLowerCase() === String(username || '').trim().toLowerCase()
        ) ? String(username || '') : '';
        return (
            <>
                {lookup.status === 'loading' && <small role="status">Checking usernames for this mobile number...</small>}
                {lookup.message && (
                    <small
                        role={lookup.conflict || lookup.status === 'error' ? 'alert' : 'status'}
                        className={lookup.conflict || lookup.status === 'error'
                            ? 'closure-customer-lookup-error'
                            : 'closure-customer-lookup-message'}
                    >
                        {lookup.message}
                    </small>
                )}
                {lookup.usernames?.length > 0 && (
                    <select
                        className="form-control"
                        aria-label="Existing usernames for this mobile number"
                        value={selectedUsername}
                        onChange={(event) => {
                            const nextUsername = event.target.value;
                            updateCompletionField(formKey, 'username', nextUsername);
                            lookupCustomerUsernames(job, formKey, nextUsername, mobile);
                        }}
                    >
                        <option value="">Select matching username</option>
                        {lookup.usernames.map((name) => <option key={name} value={name}>{name}</option>)}
                    </select>
                )}
            </>
        );
    };

    const completeInstallation = async (event, job, device = null) => {
        event.preventDefault();
        const sequence = Number(device?.device_sequence || 1);
        const formKey = `${job.closure_id}:${sequence}`;
        const form = completionForms[formKey] || {};
        const isMultiDevice = Boolean(device && Number(job.device_count) > 1);
        const shareUsername = sameUsernameByClosure[job.closure_id] ?? defaultSameUsername(job);
        const sharedUsername = completionForms[`${job.closure_id}:shared`]?.username ||
            job.devices?.find((item) => item.customer_username)?.customer_username ||
            job.customer_name ||
            job.username ||
            '';
        const sharedMobile = completionForms[`${job.closure_id}:shared`]?.mobile_no ??
            job.devices?.find((item) => item.customer_primary_mobile_no)?.customer_primary_mobile_no ??
            job.primary_mobile_no ??
            '';
        const username = form.username ??
            device?.customer_username ??
            job.customer_name ??
            job.username ??
            '';
        const mobileNo = isMultiDevice && shareUsername
            ? sharedMobile
            : form.mobile_no ?? device?.customer_primary_mobile_no ?? job.primary_mobile_no ?? '';
        const lookupKey = isMultiDevice && shareUsername
            ? `${job.closure_id}:shared`
            : formKey;
        const customerLookup = customerLookups[lookupKey];
        if (customerLookup?.conflict || customerLookup?.status === 'loading') {
            setError(customerLookup.message || 'Select a username linked to this customer mobile number.');
            return;
        }
        if (isMultiDevice && shareUsername && !/^[A-Za-z0-9._-]{1,100}$/.test(sharedUsername)) {
            setError('Enter a valid username for all vehicles.');
            return;
        }
        if (!/^\d{10}$/.test(mobileNo)) {
            setError('Enter a valid 10-digit mobile number.');
            return;
        }
        const deviceDefaults = isMultiDevice
            ? {
                vehicle_number: device.vehicle_number || (sequence === 1 ? job.vehicle_number : ''),
                vehicle_type: device.vehicle_type || job.vehicle_type || '',
                device_type: device.device_type || job.device_type || '',
                sale_amount: device.sale_amount ?? ''
            }
            : {
                vehicle_number: device?.vehicle_number || job.vehicle_number || ''
            };
        const saleAmount = form.sale_amount ?? deviceDefaults.sale_amount ?? job.amount ?? '';
        const totalAmount = form.total_amount ?? saleAmount;
        setSavingClosureId(job.closure_id);
        setError('');
        setMessage('');
        try {
            const response = await api.post('/crm_closures/complete.php', {
                closure_id: Number(job.closure_id),
                action: 'complete',
                ...(isMultiDevice
                    ? { device_sequence: sequence }
                    : {}),
                ...deviceDefaults,
                ...form,
                username,
                mobile_no: mobileNo,
                sale_amount: saleAmount,
                total_amount: totalAmount,
                validity_months: Number(
                    form.validity_months ??
                    device?.validity_months ??
                    job.validity_months ??
                    0
                ),
                amount_paid: form.amount_paid ?? '0',
                payment_status: getPaymentStatus(form.amount_paid ?? '0', totalAmount),
                payment_mode: form.payment_mode ?? '',
                transaction_id: form.transaction_id ?? '',
                ...(isMultiDevice && shareUsername ? { username: sharedUsername } : {})
            });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to complete installation.');
                return;
            }
            const customerName = job.customer_name || job.username || job.lead_name || 'Customer';
            const vehicleNumber = form.vehicle_number ||
                device?.vehicle_number ||
                (sequence === 1 ? job.vehicle_number : '');
            setMessage(
                `${response.data.message} Customer: ${customerName}.` +
                (vehicleNumber ? ` Vehicle: ${vehicleNumber}.` : '')
            );
            await loadJobs();
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to complete installation.');
        } finally {
            setSavingClosureId(null);
        }
    };

    const renderSingleDeviceForm = (job, device) => {
        const formKey = `${job.closure_id}:${device.device_sequence}`;
        const form = completionForms[formKey] || {};
        const primarySimOptional = isPrimarySimOptional(device.device_type ?? job.device_type);
        return (
            <form className="closure-completion-form" onSubmit={(event) => completeInstallation(event, job, device)}>
                <label>Username
                    <input className="form-control" required maxLength="100" pattern="[A-Za-z0-9._-]+" value={form.username ?? device.customer_username ?? job.customer_name ?? job.username ?? ''} onChange={(event) => {
                        const username = event.target.value;
                        updateCompletionField(formKey, 'username', username);
                        lookupCustomerUsernames(job, formKey, username, form.mobile_no ?? device.customer_primary_mobile_no ?? job.primary_mobile_no ?? '');
                    }} />
                    {renderCustomerLookup(job, formKey, form.username ?? device.customer_username ?? job.customer_name ?? job.username ?? '', form.mobile_no ?? device.customer_primary_mobile_no ?? job.primary_mobile_no ?? '')}
                </label>
                <label>Mobile Number
                    <input className="form-control" type="tel" readOnly value={form.mobile_no ?? device.customer_primary_mobile_no ?? job.primary_mobile_no ?? ''} />
                </label>
                <label>Installed Vehicle Number
                    <input className="form-control" required maxLength="30" value={form.vehicle_number ?? device.vehicle_number ?? job.vehicle_number ?? ''} onChange={(event) => updateCompletionField(formKey, 'vehicle_number', event.target.value.toUpperCase())} />
                </label>
                <label>Device IMEI
                    {renderInventoryDropdown(job, device, formKey, 'imei_no', 'device', device.device_type ?? job.device_type)}
                </label>
                <label>{primarySimOptional ? 'Primary SIM (optional)' : 'Primary SIM'}
                    {renderInventoryDropdown(job, device, formKey, 'sim_no_1', 'sim', '', [form.sim_no_2])}
                </label>
                <label>Secondary SIM (optional)
                    {renderInventoryDropdown(job, device, formKey, 'sim_no_2', 'sim', '', [form.sim_no_1])}
                </label>
                <label>Validity
                    <input
                        className="form-control"
                        type="text"
                        readOnly
                        value={formatValidityMonths(device.validity_months, job.validity_months)}
                    />
                </label>
                <label>Installation Date &amp; Time
                    <input className="form-control" type="datetime-local" required value={form.installation_datetime || ''} onChange={(event) => updateCompletionField(formKey, 'installation_datetime', event.target.value)} />
                </label>
                <label>Completion Remarks (optional)
                    <textarea className="form-control" maxLength="2000" value={form.installation_remarks || ''} onChange={(event) => updateCompletionField(formKey, 'installation_remarks', event.target.value)} />
                </label>
                <label>Verification / Evidence Note (optional)
                    <textarea className="form-control" maxLength="2000" value={form.completion_evidence || ''} onChange={(event) => updateCompletionField(formKey, 'completion_evidence', event.target.value)} placeholder="Verification result, evidence reference, or URL" />
                </label>
                {renderPaymentFields(formKey, form.sale_amount ?? device.sale_amount ?? job.amount)}
                <label className="closure-completion-verified">
                    <input type="checkbox" required checked={Boolean(form.completion_verified)} onChange={(event) => updateCompletionField(formKey, 'completion_verified', event.target.checked)} />
                    Vehicle and device details verified
                </label>
                <button type="submit" className="btn btn-primary" disabled={savingClosureId !== null}>
                    {savingClosureId === job.closure_id ? 'Completing...' : 'Complete & Hand Off to Customer Management'}
                </button>
            </form>
        );
    };

    const renderMultiDeviceForm = (job, device) => {
        const formKey = `${job.closure_id}:${device.device_sequence}`;
        const form = completionForms[formKey] || {};
        const initialAmount = device.sale_amount ?? '';
        const shareUsername = sameUsernameByClosure[job.closure_id] ?? defaultSameUsername(job);
        const primarySimOptional = isPrimarySimOptional(form.device_type ?? device.device_type ?? job.device_type);
        return (
            <form className="closure-completion-form closure-device-form" onSubmit={(event) => completeInstallation(event, job, device)}>
                {!shareUsername && (
                    <>
                        <label>Username
                            <input className="form-control" required maxLength="100" pattern="[A-Za-z0-9._-]+" value={form.username ?? device.customer_username ?? job.customer_name ?? job.username ?? ''} onChange={(event) => {
                                const username = event.target.value;
                                updateCompletionField(formKey, 'username', username);
                                lookupCustomerUsernames(job, formKey, username, form.mobile_no ?? device.customer_primary_mobile_no ?? job.primary_mobile_no ?? '');
                            }} />
                            {renderCustomerLookup(job, formKey, form.username ?? device.customer_username ?? job.customer_name ?? job.username ?? '', form.mobile_no ?? device.customer_primary_mobile_no ?? job.primary_mobile_no ?? '')}
                        </label>
                        <label>Mobile Number
                            <input className="form-control" type="tel" readOnly value={form.mobile_no ?? device.customer_primary_mobile_no ?? job.primary_mobile_no ?? ''} />
                        </label>
                    </>
                )}
                <label>Vehicle Registration Number
                    <input className="form-control" required maxLength="30" value={form.vehicle_number ?? device.vehicle_number ?? (device.device_sequence === 1 ? job.vehicle_number : '')} onChange={(event) => updateCompletionField(formKey, 'vehicle_number', event.target.value.toUpperCase())} />
                </label>
                <label>Vehicle Type
                    <select className="form-control" required value={form.vehicle_type ?? device.vehicle_type ?? job.vehicle_type ?? ''} onChange={(event) => updateCompletionField(formKey, 'vehicle_type', event.target.value)}>
                        <option value="">Select vehicle type</option>
                        {vehicleTypes.map((type) => <option key={type.id} value={type.vehicle_type}>{type.vehicle_type}</option>)}
                    </select>
                </label>
                <label>Device Type
                    <select className="form-control" required value={form.device_type ?? device.device_type ?? job.device_type ?? ''} onChange={(event) => updateCompletionField(formKey, 'device_type', event.target.value)}>
                        <option value="">Select device type</option>
                        {deviceTypes.map((type) => <option key={type.id} value={type.device_type}>{type.device_type}</option>)}
                    </select>
                </label>
                <label>Device Sale Amount
                    <input className="form-control" type="number" required readOnly value={form.sale_amount ?? initialAmount} />
                </label>
                <label>Device IMEI
                    {renderInventoryDropdown(job, device, formKey, 'imei_no', 'device', form.device_type ?? device.device_type ?? job.device_type)}
                </label>
                <label>{primarySimOptional ? 'Primary SIM (optional)' : 'Primary SIM'}
                    {renderInventoryDropdown(job, device, formKey, 'sim_no_1', 'sim', '', [form.sim_no_2])}
                </label>
                <label>Secondary SIM (optional)
                    {renderInventoryDropdown(job, device, formKey, 'sim_no_2', 'sim', '', [form.sim_no_1])}
                </label>
                <label>Validity
                    <input
                        className="form-control"
                        type="text"
                        readOnly
                        value={formatValidityMonths(device.validity_months, job.validity_months)}
                    />
                </label>
                <label>Installation Date &amp; Time
                    <input className="form-control" type="datetime-local" required value={form.installation_datetime || ''} onChange={(event) => updateCompletionField(formKey, 'installation_datetime', event.target.value)} />
                </label>
                <label>Installation Remarks (optional)
                    <textarea className="form-control" maxLength="2000" value={form.installation_remarks || ''} onChange={(event) => updateCompletionField(formKey, 'installation_remarks', event.target.value)} />
                </label>
                <label>Verification / Evidence Note (optional)
                    <textarea className="form-control" maxLength="2000" value={form.completion_evidence || ''} onChange={(event) => updateCompletionField(formKey, 'completion_evidence', event.target.value)} placeholder="Verification result, evidence reference, or URL" />
                </label>
                {renderPaymentFields(formKey, form.sale_amount ?? initialAmount)}
                <label className="closure-completion-verified">
                    <input type="checkbox" required checked={Boolean(form.completion_verified)} onChange={(event) => updateCompletionField(formKey, 'completion_verified', event.target.checked)} />
                    Vehicle and device details verified
                </label>
                <button type="submit" className="btn btn-primary" disabled={savingClosureId !== null}>
                    {savingClosureId === job.closure_id ? 'Completing...' : `Complete Device ${device.device_sequence}`}
                </button>
            </form>
        );
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>My Installations</h2>
                    <p className="page-subtitle">Approved installation work assigned to your linked personnel account.</p>
                </div>
                <button type="button" className="btn btn-outline" onClick={() => {
                    setLoading(true);
                    loadJobs();
                }} disabled={loading}>
                    <RefreshCw size={16} /> Refresh
                </button>
            </div>
            {error && <div className="alert alert-danger" role="alert">{error}</div>}
            {message && <div className="alert alert-success" role="status">{message}</div>}
            <section className="card closure-workflow-card">
                {loading ? (
                    <p>Loading assigned installations...</p>
                ) : paginatedItems.length === 0 ? (
                    <p>{isSuperAdmin ? 'No assigned installations were found.' : 'No installation jobs are assigned to this account.'}</p>
                ) : (
                    <div className="installer-job-list">
                        {paginatedItems.map((job) => {
                            const devices = job.devices || [];
                            const multiDeviceOrder = Number(job.device_count) > 1;
                            const orderTotal = devices.reduce((total, device) => {
                                const deviceForm = completionForms[`${job.closure_id}:${device.device_sequence}`] || {};
                                const fallbackAmount = Number(job.device_count) === 1 && Number(device.device_sequence) === 1
                                    ? job.amount
                                    : 0;
                                const amount = Number(deviceForm.sale_amount ?? device.sale_amount ?? fallbackAmount);
                                return total + (Number.isFinite(amount) ? amount : 0);
                            }, 0);
                            const orderSharedKey = `${job.closure_id}:shared`;
                            const shareUsername = sameUsernameByClosure[job.closure_id] ?? defaultSameUsername(job);
                            const sharedUsername = completionForms[orderSharedKey]?.username ??
                                devices.find((device) => device.customer_username)?.customer_username ??
                                job.customer_name ??
                                job.username ??
                                '';
                            const jobCollapsed = Boolean(collapsedJobs[job.closure_id]);
                            return (
                                <article className={`installer-job-card${jobCollapsed ? ' is-collapsed' : ''}`} key={job.closure_id}>
                                    <header className="installer-job-header">
                                        <div>
                                            <h3>{job.customer_name || job.username || job.lead_name}</h3>
                                            <p>Lead: {job.lead_name} · {job.primary_mobile_no || job.lead_mobile}</p>
                                        </div>
                                        <div className="installer-job-header-actions">
                                            <span className="installer-job-status">{getInstallationStatusLabel(job.submission_status)}</span>
                                            <button
                                                type="button"
                                                className="btn btn-outline installer-collapse-button"
                                                aria-expanded={!jobCollapsed}
                                                onClick={() => setCollapsedJobs((current) => ({
                                                    ...current,
                                                    [job.closure_id]: !current[job.closure_id]
                                                }))}
                                            >
                                                {jobCollapsed ? <ChevronDown size={16} /> : <ChevronUp size={16} />}
                                                {jobCollapsed ? 'Expand' : 'Shrink'}
                                            </button>
                                        </div>
                                    </header>
                                    {!jobCollapsed && (
                                    <>
                                    <div className="installer-job-summary">
                                        <span><strong>Username:</strong> {job.customer_name || job.username || '—'}</span>
                                        <span><strong>Location:</strong> {job.customer_location || job.location || '—'}</span>
                                        <span><strong>Customer Mobile:</strong> {job.customer_number || '—'}</span>
                                        <span><strong>Commitment:</strong> {formatDate(job.commitment_date)}</span>
                                        <span><strong>Assigned:</strong> {formatDate(job.installation_assigned_at)}</span>
                                        <span><strong>Assigned installation person:</strong> {job.installation_person_name || '—'}</span>
                                        <span><strong>Lead closure person:</strong> {job.lead_closure_person_name || '—'}</span>
                                        <span><strong>Lead owner:</strong> {job.lead_owner_name || '—'}</span>
                                        <span><strong>Installation status:</strong> {getInstallationStatusLabel(job.submission_status)}</span>
                                        <span>
                                            <strong>Installation priority:</strong>{' '}
                                            <span className={`installer-priority-badge ${String(job.installation_priority || 'Medium').toLowerCase()}`}>
                                                {job.installation_priority || 'Medium'}
                                            </span>
                                        </span>
                                        <span><strong>Complete by:</strong> {job.installation_due_at ? formatDateTime(job.installation_due_at) : 'No deadline set'}</span>
                                        <span><strong>Device count:</strong> {job.total_devices ?? devices.length}</span>
                                        <span><strong>Installed:</strong> {job.installed_devices ?? 0}</span>
                                        <span><strong>Pending:</strong> {job.pending_devices ?? job.device_count}</span>
                                        <span><strong>Awaiting verification:</strong> {job.pending_verification_devices ?? 0}</span>
                                        <span><strong>Returned:</strong> {job.rejected_verification_devices ?? 0}</span>
                                        <span><strong>Technician rejected:</strong> {job.technician_rejected_devices ?? 0}</span>
                                        <span><strong>Overall vehicle total:</strong> {new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' }).format(orderTotal)}</span>
                                    </div>
                                    {!isSuperAdmin && job.submission_status === 'Approved' && (
                                        <button type="button" className="btn btn-primary installer-start-button" disabled={savingClosureId !== null} onClick={() => startInstallation(job)}>
                                            {savingClosureId === job.closure_id ? 'Starting...' : 'Start Installation'}
                                        </button>
                                    )}
                                    {!isSuperAdmin && multiDeviceOrder && job.submission_status === 'Installation In Progress' && (
                                        <div className="installer-shared-username">
                                            <label className="closure-completion-verified">
                                                <input
                                                    type="checkbox"
                                                    checked={shareUsername}
                                                    onChange={(event) => setSameUsernameByClosure((current) => ({
                                                        ...current,
                                                        [job.closure_id]: event.target.checked
                                                    }))}
                                                />
                                                Use the same username and mobile number for all vehicles
                                            </label>
                                            {shareUsername && (
                                                <>
                                                    <label>Username for all vehicles
                                                        <input
                                                            className="form-control"
                                                            required
                                                            maxLength="100"
                                                            pattern="[A-Za-z0-9._-]+"
                                                            value={sharedUsername}
                                                            onChange={(event) => {
                                                                const username = event.target.value;
                                                                updateCompletionField(orderSharedKey, 'username', username);
                                                                lookupCustomerUsernames(
                                                                    job,
                                                                    orderSharedKey,
                                                                    username,
                                                                    completionForms[orderSharedKey]?.mobile_no ?? devices.find((device) => device.customer_primary_mobile_no)?.customer_primary_mobile_no ?? job.primary_mobile_no ?? ''
                                                                );
                                                            }}
                                                        />
                                                        {renderCustomerLookup(
                                                            job,
                                                            orderSharedKey,
                                                            sharedUsername,
                                                            completionForms[orderSharedKey]?.mobile_no ?? devices.find((device) => device.customer_primary_mobile_no)?.customer_primary_mobile_no ?? job.primary_mobile_no ?? ''
                                                        )}
                                                    </label>
                                                    <label>Mobile Number for all vehicles
                                                        <input
                                                            className="form-control"
                                                            type="tel"
                                                            readOnly
                                                            value={completionForms[orderSharedKey]?.mobile_no ?? devices.find((device) => device.customer_primary_mobile_no)?.customer_primary_mobile_no ?? job.primary_mobile_no ?? ''}
                                                        />
                                                    </label>
                                                </>
                                            )}
                                        </div>
                                    )}
                                    <div className="installer-device-list">
                                        {devices.map((device) => {
                                            const completed = device.installation_status === 'Completed';
                                            const deviceKey = `${job.closure_id}-${device.device_sequence}`;
                                            const technicianNoteKey = `${job.closure_id}:${device.device_sequence}`;
                                            const deviceCollapsed = Boolean(collapsedDevices[deviceKey]);
                                            return (
                                                <section className={`installer-device-card${deviceCollapsed ? ' is-collapsed' : ''}`} key={deviceKey}>
                                                    <header className="installer-device-header">
                                                        <h4>Device {device.device_sequence} <span>— {completed ? 'Installed' : 'Pending'}</span></h4>
                                                        <div className="installer-device-header-actions">
                                                            {device.sale_amount && <strong>Sale amount: {device.sale_amount}</strong>}
                                                            <button
                                                                type="button"
                                                                className="btn btn-outline installer-collapse-button"
                                                                aria-expanded={!deviceCollapsed}
                                                                onClick={() => setCollapsedDevices((current) => ({
                                                                    ...current,
                                                                    [deviceKey]: !current[deviceKey]
                                                                }))}
                                                            >
                                                                {deviceCollapsed ? <ChevronDown size={16} /> : <ChevronUp size={16} />}
                                                                {deviceCollapsed ? 'Expand' : 'Shrink'}
                                                            </button>
                                                        </div>
                                                    </header>
                                                    {!deviceCollapsed && (
                                                    <>
                                                    {!completed && (
                                                        <p className="installer-device-pending">
                                                            <strong>Vehicle:</strong> {device.vehicle_number || '—'}
                                                        </p>
                                                    )}
                                                    {completed ? (
                                                        <div className="installer-device-details">
                                                            <span><strong>Username:</strong> {device.customer_username || job.customer_name || job.username || '—'}</span>
                                                            <span><strong>Mobile:</strong> {device.customer_primary_mobile_no || job.primary_mobile_no || '—'}</span>
                                                            <span><strong>Vehicle:</strong> {device.vehicle_number || '—'}</span>
                                                            <span><strong>Vehicle type:</strong> {device.vehicle_type || '—'}</span>
                                                            <span><strong>Device type:</strong> {device.device_type || '—'}</span>
                                                            <span><strong>IMEI:</strong> {device.imei_no || '—'}</span>
                                                            <span><strong>SIM:</strong> {device.sim_no_1 || '—'}{device.sim_no_2 ? ` / ${device.sim_no_2}` : ''}</span>
                                                            <span><strong>Installed:</strong> {formatDate(device.installation_datetime)}</span>
                                                            <span><strong>Customer verification:</strong> {device.verification_status || 'Not Submitted'}</span>
                                                            <span><strong>Payment:</strong> {device.payment_status || '—'} · {device.payment_mode || 'No method'} · Paid {device.amount_paid ?? '—'} / {device.total_amount ?? device.sale_amount ?? '—'}{device.transaction_id ? ` · Transaction ${device.transaction_id}` : ''}</span>
                                                            {device.installation_remarks && <span className="installer-device-remarks"><strong>Remarks:</strong> {device.installation_remarks}</span>}
                                                            {device.verification_status === 'Rejected' && (
                                                                <p className="alert alert-warning">
                                                                    Returned to the assigned lead owner for correction.
                                                                    {device.verification_rejection_reason ? ` Reason: ${device.verification_rejection_reason}` : ''}
                                                                </p>
                                                            )}
                                                        </div>
                                                    ) : device.technician_rejection_status === 'Rejected' ? (
                                                        <p className="alert alert-warning">
                                                            This vehicle was rejected by the assigned technician.
                                                            {device.technician_rejection_note ? ` Note: ${device.technician_rejection_note}` : ''}
                                                        </p>
                                                    ) : job.submission_status === 'Installation In Progress' ? (
                                                        isSuperAdmin
                                                            ? <p className="installer-device-pending">Assigned installation person {device.device_installation_person_name || job.installation_person_name || ''} is completing this device.</p>
                                                            : multiDeviceOrder
                                                                ? renderMultiDeviceForm(job, device)
                                                                : renderSingleDeviceForm(job, device)
                                                    ) : job.submission_status === 'Approved' && isSuperAdmin ? (
                                                        <p className="installer-device-pending">Waiting for {device.device_installation_person_name || job.installation_person_name || 'the assigned installer'} to start this installation.</p>
                                                    ) : (
                                                        <p className="installer-device-pending">Device details can be entered after the installation is started.</p>
                                                    )}
                                                    {!completed && device.technician_rejection_status !== 'Rejected' && !isSuperAdmin &&
                                                        ['Approved', 'Installation In Progress'].includes(job.submission_status) && (
                                                        <div className="installer-technician-rejection">
                                                            <label>Technician Notes
                                                                <textarea
                                                                    className="form-control"
                                                                    rows="3"
                                                                    maxLength="2000"
                                                                    value={technicianNotes[technicianNoteKey] || ''}
                                                                    disabled={savingClosureId !== null}
                                                                    onChange={(event) => setTechnicianNotes((current) => ({
                                                                        ...current,
                                                                        [technicianNoteKey]: event.target.value
                                                                    }))}
                                                                    placeholder="Example: Today I'm not available."
                                                                />
                                                            </label>
                                                            <div className="installer-technician-actions">
                                                                <button
                                                                    type="button"
                                                                    className="btn btn-primary"
                                                                    disabled={savingClosureId !== null}
                                                                    onClick={() => submitTechnicianAction(job, device, 'send_note')}
                                                                >
                                                                    {savingClosureId === job.closure_id ? 'Sending...' : 'Send'}
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    className="btn btn-danger"
                                                                    disabled={savingClosureId !== null}
                                                                    onClick={() => submitTechnicianAction(job, device, 'reject_assignment')}
                                                                >
                                                                    Reject
                                                                </button>
                                                            </div>
                                                        </div>
                                                    )}
                                                    </>
                                                    )}
                                                </section>
                                            );
                                        })}
                                    </div>
                                    </>
                                    )}
                                </article>
                            );
                        })}
                    </div>
                )}
                <Pagination
                    currentPage={page}
                    pageSize={pageSize}
                    totalItems={totalItems}
                    onPageChange={setPage}
                    onPageSizeChange={setPageSize}
                    itemName="installations"
                />
            </section>
        </div>
    );
};

export default InstallerJobsPage;
