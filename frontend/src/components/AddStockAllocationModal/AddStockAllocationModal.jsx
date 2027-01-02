import { useState, useEffect } from 'react';
import { Trash2 } from 'lucide-react';
import api from '../../services/api';
import SearchableDropdown from '../SearchableDropdown/SearchableDropdown';
import Modal from '../Modal/Modal';
import DateInput from '../DateInput';
import { softwareDropdownOptions } from '../../constants/software';
import { usePaymentModes } from '../../constants/paymentModes';
import { showGlobalError } from '../../context/ErrorContext';
import { fetchAllPaginatedRecords } from '../../utils/fetchAllPaginatedRecords';

const getDealerAssignedSoftware = (dealer) => {
    if (!dealer) return [];
    if (Array.isArray(dealer.software_list) && dealer.software_list.length > 0) {
        return dealer.software_list.map(s => String(s).trim()).filter(Boolean);
    }
    if (typeof dealer.software === 'string' && dealer.software.trim() !== '') {
        return dealer.software.split(',').map(s => s.trim()).filter(Boolean);
    }
    return [];
};

const AddStockAllocationModal = ({ onClose, onSuccess, ownerType, ownersList }) => {
    const PAYMENT_MODES = usePaymentModes();
    const safeOwnersList = Array.isArray(ownersList) ? ownersList : [];
    const [activeOwners, setActiveOwners] = useState([]);
    const [ownerLoading, setOwnerLoading] = useState(ownerType === 'dealer');
    const [ownerError, setOwnerError] = useState('');
    const [stockError, setStockError] = useState('');
    const allocationOwners = ownerType === 'dealer' || ownerType === 'technician' ? activeOwners : safeOwnersList;
    const ownerOptions = allocationOwners.map((owner) => ({
        value: owner.id,
        label: `${owner.dealer_name || owner.technician_name || 'Unknown'}${owner.installation_status ? ` - ${owner.installation_status}` : ''}`
    }));
    const allocationTypeOptions = [
        { value: 'device', label: 'Devices' },
        { value: 'sim', label: 'SIMs' },
        { value: 'both', label: 'Both Devices & SIMs' }
    ];
    const paymentModeOptions = PAYMENT_MODES.map((mode) => ({ value: mode, label: mode }));

    const [selectedOwner, setSelectedOwner] = useState('');
    const [allocationType, setAllocationType] = useState('device');
    const [deviceCount, setDeviceCount] = useState(1);
    const [simCount, setSimCount] = useState(1);
    const [devices, setDevices] = useState([{ id: Date.now(), date: '', item_id: '', amount: '', notes: '' }]);
    const [sims, setSims] = useState([{ id: Date.now() + 1, date: '', item_id: '', validity_id: '', voice_sim: false, amount: '', notes: '' }]);
    const [simValidities, setSimValidities] = useState([]);
    const [validityLoading, setValidityLoading] = useState(false);
    const [validityError, setValidityError] = useState('');
    const validityOptions = simValidities.map((validity) => ({
        value: validity.id,
        label: `${validity.months} Months`
    }));
    const [totalAmount, setTotalAmount] = useState('');
    const [amountPaid, setAmountPaid] = useState('');
    const [paymentMode, setPaymentMode] = useState('');
    const [transactionId, setTransactionId] = useState('');
    const [paymentDate, setPaymentDate] = useState(() => {
        const today = new Date();
        return `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
    });
    const [software, setSoftware] = useState('');
    const [availableDevices, setAvailableDevices] = useState([]);
    const [availableSims, setAvailableSims] = useState([]);
    const [stockLoading, setStockLoading] = useState(false);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    const triggerError = (msg) => {
        setError(msg);
        showGlobalError(msg);
    };

    const selectedDealer = ownerType === 'dealer' ? allocationOwners.find(d => Number(d.id) === Number(selectedOwner)) : null;
    const assignedSoftware = getDealerAssignedSoftware(selectedDealer);
    const availableSoftwareOptions = (ownerType === 'dealer' && assignedSoftware.length > 0)
        ? assignedSoftware.map(s => ({ value: s, label: s }))
        : softwareDropdownOptions;

    const dealerRequiresPayment = ownerType === 'dealer' && selectedDealer?.installation_status === 'Not Willing';
    const amountPaidEntered = String(amountPaid ?? '').trim() !== '';
    const pendingAmount = Math.max(0, Number(totalAmount || 0) - Number(amountPaid || 0));
    const paymentStatus = Number(totalAmount || 0) <= 0 ? '' : pendingAmount <= 0 ? 'Paid' : Number(amountPaid || 0) > 0 ? 'Partially Paid' : 'Not Paid';
    const paymentAmountIsPositive = Number(amountPaid || 0) > 0;
    const paymentFieldsComplete = (!dealerRequiresPayment || String(totalAmount ?? '').trim() !== '') && (!paymentAmountIsPositive || (String(paymentMode ?? '').trim() !== '' && paymentDate !== ''));
    const transactionRequired = paymentAmountIsPositive && paymentMode && paymentMode !== 'Cash';
    const paymentValuesAreValid = ownerType !== 'dealer' || (
        Number.isFinite(Number(totalAmount)) &&
        Number.isFinite(Number(pendingAmount)) &&
        Number(totalAmount) >= 0 &&
        Number(amountPaid) >= 0 &&
        Number(amountPaid) <= Number(totalAmount)
    );
    const activeDevices = allocationType === 'sim' ? [] : devices;
    const activeSims = allocationType === 'device' ? [] : sims;
    const canSubmitAllocation = !loading && (
        selectedOwner &&
        (!dealerRequiresPayment || (String(totalAmount).trim() !== '' && Number.isFinite(Number(totalAmount)) && Number(totalAmount) > 0)) &&
        activeDevices.every((row) => row.date && row.item_id) &&
        activeSims.every((row) => row.date && row.item_id && (ownerType !== 'dealer' || row.validity_id)) &&
        (activeDevices.length > 0 || activeSims.length > 0) &&
        (ownerType !== 'dealer' || (
            paymentFieldsComplete &&
            paymentValuesAreValid &&
            (activeSims.length === 0 || (!validityLoading && !validityError))
        ))
    );

    useEffect(() => {
        let isCurrent = true;
        const fetchActiveOwners = async () => {
            setOwnerLoading(true);
            setOwnerError('');
            try {
                const isDealer = ownerType === 'dealer';
                const response = await api.get(isDealer
                    ? '/dealers/list.php?for_allocation=1'
                    : '/technicians/list.php?for_allocation=1');
                if (!response.data?.success) {
                    throw new Error(response.data?.message || `Failed to load active ${ownerType}s.`);
                }

                const owners = response.data?.data?.[isDealer ? 'dealers' : 'technicians'];
                if (!Array.isArray(owners)) {
                    throw new Error(`The active ${ownerType} list returned an invalid response.`);
                }
                if (isCurrent) {
                    setActiveOwners(owners.filter((owner) => String(owner.status || '').trim().toLowerCase() === 'active'));
                }
            } catch (err) {
                if (isCurrent) {
                    setActiveOwners([]);
                    setOwnerError(err.response?.data?.message || err.message || `Failed to load active ${ownerType}s.`);
                }
            } finally {
                if (isCurrent) setOwnerLoading(false);
            }
        };

        fetchActiveOwners();
        return () => {
            isCurrent = false;
        };
    }, [ownerType]);

    useEffect(() => {
        let isCurrent = true;
        if (ownerType !== 'dealer') {
            setSimValidities([]);
            setValidityError('');
            return undefined;
        }

        const fetchSimValidities = async () => {
            setValidityLoading(true);
            setValidityError('');
            try {
                const validities = await fetchAllPaginatedRecords('/sim_validities/list.php', 'validities');
                if (!isCurrent) return;
                setSimValidities(validities.filter((validity) =>
                    String(validity.status || 'active').trim().toLowerCase() === 'active'
                ));
            } catch (fetchError) {
                if (!isCurrent) return;
                setSimValidities([]);
                setValidityError(fetchError.response?.data?.message || fetchError.message || 'Unable to load SIM validities.');
            } finally {
                if (isCurrent) setValidityLoading(false);
            }
        };

        fetchSimValidities();
        return () => {
            isCurrent = false;
        };
    }, [ownerType]);

    useEffect(() => {
        if (ownerType === 'dealer' && selectedOwner) {
            const dealer = allocationOwners.find(d => Number(d.id) === Number(selectedOwner));
            const assigned = getDealerAssignedSoftware(dealer);
            if (assigned.length > 0) {
                if (software && !assigned.includes(software)) {
                    setSoftware('');
                }
            }
        }
    }, [selectedOwner, ownerType, allocationOwners, software]);

    useEffect(() => {
        let isCurrent = true;
        const fetchStock = async () => {
            setStockLoading(true);
            setStockError('');
            setAvailableDevices([]);
            setAvailableSims([]);
            try {
                const requests = allocationType === 'device'
                    ? [api.get('/devices/list.php', { params: { for_allocation: 1 } })]
                    : allocationType === 'sim'
                        ? [api.get('/sims/list.php', { params: { for_allocation: 1 } })]
                        : [
                            api.get('/devices/list.php', { params: { for_allocation: 1 } }),
                            api.get('/sims/list.php', { params: { for_allocation: 1 } })
                        ];
                const responses = await Promise.all(requests);
                const getAvailableOptions = (response, key, type) => {
                    if (!response.data?.success) {
                        throw new Error(response.data?.message || `Failed to load available ${type}s.`);
                    }
                    const records = response.data?.data?.[key];
                    if (!Array.isArray(records)) {
                        throw new Error(`The available ${type} list returned an invalid response.`);
                    }
                    return records
                        .filter((item) => String(item.status || '').trim().toLowerCase() === 'available')
                        .map((item) => ({
                            value: item.id,
                            label: type === 'device'
                                ? `${item.imei_no} (${item.model_name})`
                                : `${item.sim_no}${item.sim_type ? ` (${item.sim_type})` : ''}`,
                            sim_validity_id: item.sim_validity_id ?? ''
                        }));
                };
                if (!isCurrent) return;
                if (allocationType !== 'sim') setAvailableDevices(getAvailableOptions(responses[0], 'devices', 'device'));
                if (allocationType !== 'device') {
                    const simResponse = responses[allocationType === 'both' ? 1 : 0];
                    setAvailableSims(getAvailableOptions(simResponse, 'sims', 'SIM'));
                }
            } catch (err) {
                if (isCurrent) {
                    setAvailableDevices([]);
                    setAvailableSims([]);
                    setStockError(err.response?.data?.message || err.message || 'Failed to load available stock.');
                }
            } finally {
                if (isCurrent) setStockLoading(false);
            }
        };

        fetchStock();
        return () => {
            isCurrent = false;
        };
    }, [allocationType]);

    useEffect(() => {
        const count = parseInt(deviceCount) || 1;
        if (count > devices.length) {
            const newItems = [...devices];
            for (let i = devices.length; i < count; i++) {
                const firstRow = devices[0] || {};
                newItems.push({
                    id: Date.now() + i,
                    date: firstRow.date || '',
                    item_id: '',
                    amount: '',
                    notes: ''
                });
            }
            setDevices(newItems);
        } else if (count < devices.length && count > 0) {
            setDevices(devices.slice(0, count));
        }
    }, [deviceCount]);

    useEffect(() => {
        const count = parseInt(simCount) || 1;
        if (count > sims.length) {
            const newItems = [...sims];
            for (let i = sims.length; i < count; i++) {
                newItems.push({ id: Date.now() + i, date: sims[0]?.date || '', item_id: '', validity_id: '', voice_sim: false, amount: '', notes: '' });
            }
            setSims(newItems);
        } else if (count < sims.length && count > 0) {
            setSims(sims.slice(0, count));
        }
    }, [simCount]);

    const handleItemChange = (type, id, field, value) => {
        const collection = type === 'device' ? devices : sims;
        const updated = collection.map((item) => {
            if (item.id !== id) return item;
            const nextItem = { ...item, [field]: value };
            if (type === 'sim' && field === 'item_id' && ownerType === 'dealer' && !item.validity_id) {
                const selectedSim = availableSims.find((sim) => String(sim.value) === String(value));
                const defaultValidity = simValidities.find((validity) =>
                    String(validity.id) === String(selectedSim?.sim_validity_id)
                );
                if (defaultValidity) nextItem.validity_id = String(defaultValidity.id);
            }
            return nextItem;
        });
        type === 'device' ? setDevices(updated) : setSims(updated);

        if (field === 'amount') {
            const allItems = type === 'device' ? [...updated, ...sims] : [...devices, ...updated];
            const newTotal = allItems.reduce((sum, item) => sum + (parseFloat(item.amount) || 0), 0);
            setTotalAmount(newTotal.toFixed(2));
            if (amountPaid !== '' && Number(amountPaid) <= newTotal) {
                setError((currentError) => currentError === 'Amount Paid cannot be greater than Total Amount.' ? '' : currentError);
            }
        }
    };

    const removeRow = (type, id) => {
        const collection = type === 'device' ? devices : sims;
        if (collection.length > 1) {
            const updated = collection.filter(item => item.id !== id);
            type === 'device' ? setDevices(updated) : setSims(updated);
            type === 'device' ? setDeviceCount(prev => Math.max(1, Number(prev) - 1)) : setSimCount(prev => Math.max(1, Number(prev) - 1));

            const allItems = type === 'device' ? [...updated, ...sims] : [...devices, ...updated];
            const newTotal = allItems.reduce((sum, item) => sum + (parseFloat(item.amount) || 0), 0);
            setTotalAmount(newTotal.toFixed(2));
            if (amountPaid !== '' && Number(amountPaid) <= newTotal) {
                setError((currentError) => currentError === 'Amount Paid cannot be greater than Total Amount.' ? '' : currentError);
            }
        }
    };

    const submitAllocation = async (event) => {
        event.preventDefault();
        setError('');

        if (!selectedOwner) return triggerError(`Please select a ${ownerType}`);

        const validateRows = (rows, type) => {
            const seenItems = new Set();
            for (let i = 0; i < rows.length; i++) {
                const row = rows[i];
                if (!row.date) return `Row ${i + 1}: Date is required`;
                if (!row.item_id) return `Row ${i + 1}: Please select a ${type}`;
                if (seenItems.has(row.item_id)) return `Row ${i + 1}: Duplicate ${type} selection in form`;
                seenItems.add(row.item_id);
            }
            return null;
        };
        const deviceError = validateRows(activeDevices, 'device');
        const simError = validateRows(activeSims, 'SIM');
        if (deviceError || simError) return triggerError(deviceError || simError);
        if (ownerType === 'dealer' && activeSims.some((row) => !row.validity_id)) {
            return triggerError('Select a SIM validity for every dealer SIM allocation.');
        }
        const currentTotalAmount = activeDevices.concat(activeSims).reduce((sum, item) => sum + (parseFloat(item.amount) || 0), 0);
        if (dealerRequiresPayment && (!String(totalAmount).trim() || !Number.isFinite(currentTotalAmount) || currentTotalAmount <= 0)) {
            return triggerError('Total Amount is required and must be greater than 0.');
        }
        const currentAmountPaid = amountPaid === '' ? 0 : Number(amountPaid);
        const currentPendingAmount = Math.max(0, currentTotalAmount - currentAmountPaid);
        const currentPaymentStatus = currentTotalAmount <= 0 ? 'Not Paid' : currentPendingAmount <= 0 ? 'Paid' : currentAmountPaid > 0 ? 'Partially Paid' : 'Not Paid';
        if (currentAmountPaid < 0) {
            return triggerError('Amount Paid cannot be negative.');
        }
        if (currentAmountPaid > currentTotalAmount) {
            return triggerError('Amount Paid cannot exceed Total Amount.');
        }
        if (ownerType === 'dealer') {
            const dealer = allocationOwners.find(d => Number(d.id) === Number(selectedOwner));
            if (paymentAmountIsPositive && !paymentMode) {
                return triggerError('Payment Mode is required when Amount Paid is greater than zero.');
            }
            if (paymentAmountIsPositive && !paymentDate) {
                return triggerError('Payment Date is required when Amount Paid is greater than zero.');
            }

            if (dealer?.threshold_amount !== null && dealer?.threshold_amount !== '' && dealer?.threshold_amount !== undefined && activeDevices.length > 0) {
                const threshold = Number(dealer.threshold_amount);
                const currentPending = Number(dealer.pending_amount || 0);
                if (Number.isFinite(threshold) && currentPending >= threshold) {
                    return triggerError('Your pending amount exceeds the threshold amount. Clear the pending to buy GPS device.');
                }
            }

            if (dealer?.installation_status === 'Not Willing') {
                if (totalAmount === '' || (paymentAmountIsPositive && !paymentMode)) {
                    return triggerError('Payment details are mandatory for Not Willing dealers.');
                }

                const totalValue = Number(totalAmount);
                const paidValue = Number(amountPaid);
                if (!Number.isFinite(totalValue) || (amountPaidEntered && (!Number.isFinite(paidValue) || paidValue < 0 || paidValue > totalValue))) {
                    return triggerError('Payment details are invalid for Not Willing dealers.');
                }
            }

            if (software) {
                const assigned = getDealerAssignedSoftware(dealer);
                if (assigned.length > 0 && !assigned.includes(software)) {
                    return triggerError(`Selected software '${software}' is not assigned to this dealer.`);
                }
            }
        }
        if (transactionRequired && !transactionId.trim()) {
            return triggerError('Transaction ID is required for the selected Payment Mode.');
        }

        setLoading(true);
        try {
            const payload = {
                owner_type: ownerType,
                owner_id: selectedOwner,
                allocation_date: (activeDevices[0] || activeSims[0]).date,
                total_amount: currentTotalAmount,
                amount_paid: amountPaidEntered ? Number(amountPaid) : null,
                pending_amount: currentPendingAmount,
                payment_status: currentPaymentStatus,
                payment_mode: paymentMode,
                payment_date: paymentAmountIsPositive ? paymentDate : null,
                transaction_id: transactionRequired ? transactionId.trim() : null,
                software,
                devices: activeDevices.map(i => ({ id: i.item_id, allocation_date: i.date, amount: parseFloat(i.amount) || 0, notes: i.notes })),
                sims: activeSims.map(i => ({
                    id: i.item_id,
                    allocation_date: i.date,
                    validity_id: i.validity_id || null,
                    voice_sim: Boolean(i.voice_sim),
                    amount: parseFloat(i.amount) || 0,
                    notes: i.notes
                }))
            };

            const response = await api.post('/allocations/create.php', payload);
            if (response.data.success) {
                onSuccess();
            } else {
                triggerError(response.data.message || 'Failed to allocate stock');
            }
        } catch (err) {
            triggerError(err.response?.data?.message || 'Network error occurred');
        } finally {
            setLoading(false);
        }
    };

    const footer = (
        <>
            <button type="button" className="btn btn-outline" onClick={onClose} disabled={loading}>
                Cancel
            </button>
            <button
                type="button"
                className="btn btn-primary"
                onClick={() => document.getElementById('allocate-stock-form')?.requestSubmit?.()}
                disabled={!canSubmitAllocation}
            >
                {loading ? 'Allocating...' : 'Confirm Allocation'}
            </button>
        </>
    );

    return (
        <Modal isOpen={true} onClose={onClose} title="Allocate Stock" maxWidth="820px" footer={footer}>
            <form id="allocate-stock-form" onSubmit={submitAllocation}>
                {error && <div className="alert alert-danger">{error}</div>}
                {ownerError && <div className="alert alert-danger" role="alert">{ownerError}</div>}
                {stockError && <div className="alert alert-danger" role="alert">{stockError}</div>}
                {validityError && <div className="alert alert-danger" role="alert">{validityError}</div>}

                {ownerType === 'dealer' && dealerRequiresPayment && (
                    <div className="card" style={{ marginBottom: '1rem', padding: '1rem', border: '1px solid #f0b429', backgroundColor: '#fff8e1' }}>
                        <strong style={{ display: 'block', marginBottom: '0.35rem', color: '#8a5a00' }}>Payment Required</strong>
                        <span>Installation status is Not Willing. Payment details are mandatory for this allocation.</span>
                    </div>
                )}

                <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '1.5rem', marginBottom: '1.5rem' }}>
                    <div className="form-group">
                        <label className="form-label">Select {ownerType === 'dealer' ? 'Dealer' : 'Technician'} *</label>
                        <SearchableDropdown
                            options={ownerOptions}
                            value={selectedOwner}
                            onChange={setSelectedOwner}
                            disabled={ownerLoading || Boolean(ownerError)}
                            placeholder={ownerLoading
                                ? `Loading ${ownerType}s...`
                                : ownerError
                                    ? `Unable to load ${ownerType}s`
                                    : ownerOptions.length
                                        ? `Search ${ownerType}...`
                                        : ownerType === 'dealer' || ownerType === 'technician'
                                            ? `No active ${ownerType}s available`
                                            : 'No owners available'}
                        />
                    </div>

                    <div className="form-group">
                        <label className="form-label">What are you allocating?</label>
                        <SearchableDropdown
                            options={allocationTypeOptions}
                            value={allocationType}
                            onChange={(value) => {
                                setAllocationType(value);
                                setDevices([{ id: Date.now(), date: '', item_id: '', amount: '', notes: '' }]);
                                setSims([{ id: Date.now() + 1, date: '', item_id: '', validity_id: '', voice_sim: false, amount: '', notes: '' }]);
                                setDeviceCount(1);
                                setSimCount(1);
                            }}
                            placeholder="Select allocation type"
                        />
                    </div>
                </div>

                <hr style={{ margin: '1.5rem 0', borderColor: 'var(--border-color)', borderStyle: 'dashed' }} />

                {allocationType !== 'sim' && <>
                    <h4>Device Allocation</h4>
                    <div className="form-group">
                        <label className="form-label">Device Count *</label>
                        <input type="number" min="1" max="50" className="form-control" value={deviceCount} onChange={(e) => setDeviceCount(e.target.value)} />
                    </div>
                    <div className="items-list" style={{ marginBottom: '1.5rem' }}>
                        {devices.map((item, index) => (
                            <div key={item.id} className="device-row" style={{ display: 'grid', gridTemplateColumns: 'repeat(3, 1fr)', gap: '1rem', alignItems: 'start', marginBottom: '1.5rem' }}>
                                {devices.length > 1 && (
                                    <div style={{ gridColumn: '1 / -1', display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '-0.25rem' }}>
                                        <span style={{ fontSize: '0.95rem', fontWeight: 600, color: 'var(--text-color)' }}>
                                            Device {index + 1}
                                        </span>
                                        <button type="button" className="icon-btn delete" onClick={() => removeRow('device', item.id)} aria-label={`Remove device ${index + 1}`}>
                                            <Trash2 size={18} />
                                        </button>
                                    </div>
                                )}
                                <div className="form-group" style={{ marginBottom: 0 }}>
                                    <label className="form-label">Date *</label>
                                    <DateInput className="form-control" value={item.date} onChange={(value) => handleItemChange('device', item.id, 'date', value)} required />
                                </div>
                                <div className="form-group" style={{ marginBottom: 0 }}>
                                    <label className="form-label">Device Model *</label>
                                    <SearchableDropdown
                                        options={availableDevices}
                                        value={item.item_id}
                                        onChange={(value) => handleItemChange('device', item.id, 'item_id', value)}
                                        disabled={stockLoading || Boolean(stockError) || availableDevices.length === 0}
                                        placeholder={stockLoading ? 'Loading devices...' : stockError ? 'Unable to load devices' : availableDevices.length ? 'Search IMEI / model...' : 'No available devices'}
                                    />
                                </div>
                                <div className="form-group" style={{ marginBottom: 0 }}>
                                    <label className="form-label">Device Amount</label>
                                    <input type="number" step="0.01" className="form-control" value={item.amount} onChange={(e) => handleItemChange('device', item.id, 'amount', e.target.value)} placeholder="0.00" />
                                </div>
                                <div className="form-group" style={{ gridColumn: '1 / -1', marginBottom: 0 }}>
                                    <label className="form-label">Notes</label>
                                    <textarea className="form-control" rows="3" placeholder="Enter notes..." value={item.notes} onChange={(e) => handleItemChange('device', item.id, 'notes', e.target.value)} />
                                </div>
                            </div>
                        ))}
                    </div>
                </>}

                {allocationType !== 'device' && <>
                    <h4>SIM Allocation</h4>
                    <div className="form-group">
                        <label className="form-label">SIM Count *</label>
                        <input type="number" min="1" max="50" className="form-control" value={simCount} onChange={(e) => setSimCount(e.target.value)} />
                    </div>
                    <div className="items-list" style={{ marginBottom: '1.5rem' }}>
                        {sims.map((item, index) => (
                            <div key={item.id} className="device-row" style={{ display: 'grid', gridTemplateColumns: `repeat(${ownerType === 'dealer' ? 4 : 3}, 1fr)`, gap: '1rem', alignItems: 'start', marginBottom: '1.5rem' }}>
                                {sims.length > 1 && (
                                    <div style={{ gridColumn: '1 / -1', display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '-0.25rem' }}>
                                        <span style={{ fontSize: '0.95rem', fontWeight: 600, color: 'var(--text-color)' }}>
                                            SIM {index + 1}
                                        </span>
                                        <button type="button" className="icon-btn delete" onClick={() => removeRow('sim', item.id)} aria-label={`Remove SIM ${index + 1}`}>
                                            <Trash2 size={18} />
                                        </button>
                                    </div>
                                )}
                                <div className="form-group" style={{ marginBottom: 0 }}>
                                    <label className="form-label">Date *</label>
                                    <DateInput className="form-control" value={item.date} onChange={(value) => handleItemChange('sim', item.id, 'date', value)} required />
                                </div>
                                <div className="form-group" style={{ marginBottom: 0 }}>
                                    <label className="form-label">SIM No *</label>
                                    <SearchableDropdown
                                        options={availableSims}
                                        value={item.item_id}
                                        onChange={(value) => handleItemChange('sim', item.id, 'item_id', value)}
                                        disabled={stockLoading || Boolean(stockError) || availableSims.length === 0}
                                        placeholder={stockLoading ? 'Loading SIMs...' : stockError ? 'Unable to load SIMs' : availableSims.length ? 'Search SIM...' : 'No available SIMs'}
                                    />
                                    {ownerType === 'dealer' && (
                                        <label style={{ display: 'block', marginTop: '8px' }}>
                                            <input
                                                type="checkbox"
                                                checked={Boolean(item.voice_sim)}
                                                onChange={(e) => handleItemChange('sim', item.id, 'voice_sim', e.target.checked)}
                                            />
                                            {' '}Voice SIM
                                        </label>
                                    )}
                                </div>
                                {ownerType === 'dealer' && (
                                    <div className="form-group" style={{ marginBottom: 0 }}>
                                        <label className="form-label">SIM Validity *</label>
                                        <SearchableDropdown
                                            options={validityOptions}
                                            value={item.validity_id}
                                            onChange={(value) => handleItemChange('sim', item.id, 'validity_id', value)}
                                            disabled={validityLoading || Boolean(validityError) || validityOptions.length === 0}
                                            placeholder={validityLoading
                                                ? 'Loading validities...'
                                                : validityError
                                                    ? 'Unable to load validities'
                                                    : validityOptions.length
                                                        ? 'Select validity...'
                                                        : 'No active validities'}
                                        />
                                    </div>
                                )}
                                <div className="form-group" style={{ marginBottom: 0 }}>
                                    <label className="form-label">SIM Amount</label>
                                    <input type="number" step="0.01" className="form-control" value={item.amount} onChange={(e) => handleItemChange('sim', item.id, 'amount', e.target.value)} placeholder="0.00" />
                                </div>
                                <div className="form-group" style={{ gridColumn: '1 / -1', marginBottom: 0 }}>
                                    <label className="form-label">Notes</label>
                                    <textarea className="form-control" rows="3" placeholder="Enter notes..." value={item.notes} onChange={(e) => handleItemChange('sim', item.id, 'notes', e.target.value)} />
                                </div>
                            </div>
                        ))}
                    </div>
                </>}
                <div className="form-group"><label className="form-label">Software</label><SearchableDropdown options={availableSoftwareOptions} value={software} onChange={setSoftware} placeholder="Select software" /></div>

                {ownerType === 'dealer' && (
                    <>
                        <hr style={{ margin: '1.5rem 0', borderColor: 'var(--border-color)' }} />
                        <h4>Payment Details</h4>
                        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(3, 1fr)', gap: '1rem', marginTop: '1rem' }}>
                            <div className="form-group">
                                <label className="form-label">Total Amount{dealerRequiresPayment ? ' *' : ''}</label>
                                <input
                                    type="number"
                                    className="form-control"
                                    value={totalAmount}
                                    readOnly
                                />
                            </div>
                            <div className="form-group">
                                <label className="form-label">Amount Paid</label>
                                <input type="number" min="0" step="0.01" className="form-control" value={amountPaid} onChange={e => { const value = e.target.value; setAmountPaid(value); const paid = Number(value); if (value === '' || (Number.isFinite(paid) && paid <= Number(totalAmount || 0))) setError(currentError => currentError === 'Amount Paid cannot be greater than Total Amount.' ? '' : currentError); }} />
                            </div>
                            <div className="form-group">
                                <label className="form-label">Pending Amount</label>
                                <input type="number" className="form-control" value={pendingAmount.toFixed(2)} readOnly />
                            </div>
                            <div className="form-group">
                                <label className="form-label">Payment Status</label>
                                <input className="form-control" value={paymentStatus || 'No Payment Required'} readOnly />
                            </div>
                            <div className="form-group">
                                <label className="form-label">Payment Mode{paymentAmountIsPositive ? ' *' : ''}</label>
                                <SearchableDropdown
                                    options={paymentModeOptions}
                                    value={paymentMode}
                                    onChange={setPaymentMode}
                                    placeholder="Select payment mode"
                                />
                            </div>
                            <div className="form-group">
                                <label className="form-label">Payment Date{paymentAmountIsPositive ? ' *' : ''}</label>
                                <DateInput className="form-control" value={paymentDate} onChange={setPaymentDate} required={paymentAmountIsPositive} />
                            </div>
                            <div className="form-group">
                                <label className="form-label">Transaction ID{transactionRequired ? ' *' : ''}</label>
                                <input className="form-control" type="text" inputMode="numeric" maxLength={6} pattern="[0-9]{6}" value={transactionId} onChange={e => setTransactionId(e.target.value.replace(/\D/g, '').slice(0, 6))} placeholder={transactionRequired ? 'Enter 6-digit transaction ID' : 'Not required for Cash'} />
                            </div>
                        </div>
                    </>
                )}
            </form>
        </Modal>
    );
};

export default AddStockAllocationModal;
