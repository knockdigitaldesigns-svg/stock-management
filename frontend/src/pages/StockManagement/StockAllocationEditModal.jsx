import { useEffect, useRef, useState } from 'react';
import api from '../../services/api';
import Modal from '../../components/Modal/Modal';
import SearchableDropdown from '../../components/SearchableDropdown/SearchableDropdown';
import { softwareDropdownOptions } from '../../constants/software';
import { usePaymentModes } from '../../constants/paymentModes';
import { formatDate } from '../../utils/date';
import DateInput from '../../components/DateInput';
import { showGlobalError } from '../../context/ErrorContext';
import { useAuth } from '../../context/AuthContext';

const StockAllocationEditModal = ({ allocationId, onClose, onSuccess }) => {
    const PAYMENT_MODES = usePaymentModes();
    const { currentUser } = useAuth();
    const [allocation, setAllocation] = useState(null);
    const [ownerOptions, setOwnerOptions] = useState([]);
    const [form, setForm] = useState({ owner_type: '', owner_id: '', allocation_type: '', allocation_date: '', sim_given_date: '', software: '', total_amount: '', amount_paid: '', payment_mode: '', transaction_id: '', notes: '' });
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');
    const [ownerSearchLoading, setOwnerSearchLoading] = useState(false);
    const ownerSearchTimeoutRef = useRef(null);
    const ownerSearchRequestRef = useRef(0);

    const triggerError = (msg) => {
        setError(msg);
        showGlobalError(msg);
    };

    useEffect(() => {
        let isCurrent = true;
        api.get(`/stock/allocation.php?id=${allocationId}`).then((allocationResponse) => {
            const item = allocationResponse.data.data?.allocation;
            if (!allocationResponse.data?.success || !item) throw new Error(allocationResponse.data?.message || 'Allocation not found');
            if (!isCurrent) return;
            setAllocation(item);
            setForm({ owner_type: item.owner_type, owner_id: String(item.owner_id), allocation_type: item.allocation_type || 'ET', allocation_date: item.allocation_date || '', sim_given_date: item.sim_given_date || item.allocation_date || '', software: item.software || '', total_amount: String(item.total_amount ?? 0), amount_paid: String(item.amount_paid ?? 0), payment_mode: item.payment_mode || '', transaction_id: item.transaction_id || '', notes: item.notes || '' });
            const currentOwnerName = item.owner_type === 'dealer' ? item.dealer_name : item.technician_name;
            setOwnerOptions([{
                value: `${item.owner_type}:${item.owner_id}`,
                label: `${item.owner_type === 'dealer' ? 'Dealer' : 'Technician'} — ${currentOwnerName || 'Unknown'}`
            }]);
        }).catch((loadError) => {
            if (isCurrent) triggerError(loadError.response?.data?.message || loadError.message || 'Unable to load allocation.');
        }).finally(() => {
            if (isCurrent) setLoading(false);
        });
        return () => {
            isCurrent = false;
        };
    }, [allocationId]);

    useEffect(() => () => {
        if (ownerSearchTimeoutRef.current) clearTimeout(ownerSearchTimeoutRef.current);
        ownerSearchRequestRef.current += 1;
    }, []);

    const update = (key, value) => setForm((previous) => ({ ...previous, [key]: value }));
    const pending = Math.max(0, Number(form.total_amount || 0) - Number(form.amount_paid || 0));
    const status = Number(form.total_amount || 0) <= 0 ? 'No Payment Required' : Number(form.amount_paid || 0) <= 0 ? 'Not Paid' : pending <= 0 ? 'Paid' : 'Partially Paid';
    const transactionRequired = Boolean(form.payment_mode && form.payment_mode !== 'Cash');
    const isSim = Boolean(allocation?.sim_id);
    const roleName = typeof currentUser?.role === 'string'
        ? currentUser.role
        : currentUser?.role?.name || currentUser?.role_name || '';
    const isSuperAdmin = String(roleName).trim().toLowerCase().replace(/[^a-z0-9]/g, '') === 'superadmin';

    const loadOwnerOptions = (search) => {
        if (ownerSearchTimeoutRef.current) clearTimeout(ownerSearchTimeoutRef.current);
        const requestId = ++ownerSearchRequestRef.current;
        setOwnerSearchLoading(true);
        ownerSearchTimeoutRef.current = setTimeout(async () => {
            try {
                const params = { for_lookup: 1, search: search.trim(), limit: 20 };
                const [dealerResponse, technicianResponse] = await Promise.all([
                    api.get('/dealers/list.php', { params }),
                    api.get('/technicians/list.php', { params })
                ]);
                if (!dealerResponse.data?.success || !Array.isArray(dealerResponse.data?.data?.dealers)) {
                    throw new Error(dealerResponse.data?.message || 'Unable to load dealer options.');
                }
                if (!technicianResponse.data?.success || !Array.isArray(technicianResponse.data?.data?.technicians)) {
                    throw new Error(technicianResponse.data?.message || 'Unable to load technician options.');
                }

                const dealers = dealerResponse.data.data.dealers.map((dealer) => ({
                    value: `dealer:${dealer.id}`,
                    label: `Dealer — ${dealer.dealer_name}`
                }));
                const technicians = technicianResponse.data.data.technicians.map((technician) => ({
                    value: `technician:${technician.id}`,
                    label: `Technician — ${technician.technician_name}`
                }));
                const results = [...dealers, ...technicians];
                const selectedOwnerValue = `${form.owner_type}:${form.owner_id}`;
                const selectedOwner = ownerOptions.find((option) => String(option.value) === selectedOwnerValue);
                if (selectedOwner && !results.some((option) => option.value === selectedOwner.value)) {
                    results.push(selectedOwner);
                }
                if (requestId === ownerSearchRequestRef.current) setOwnerOptions(results);
            } catch (searchError) {
                if (requestId === ownerSearchRequestRef.current) {
                    triggerError(searchError.response?.data?.message || searchError.message || 'Unable to search owners.');
                }
            } finally {
                if (requestId === ownerSearchRequestRef.current) setOwnerSearchLoading(false);
            }
        }, 250);
    };

    const save = async () => {
        if (form.payment_mode && (form.amount_paid === '' || form.amount_paid === null || form.amount_paid === undefined)) return triggerError('Please enter Amount Paid.');
        if (form.amount_paid === '' || form.amount_paid === null || form.amount_paid === undefined) return triggerError('Please enter Amount Paid.');
        if (Number(form.amount_paid) < 0) return triggerError('Amount Paid cannot be negative.');
        if (Number(form.amount_paid || 0) > Number(form.total_amount || 0)) return triggerError('Amount Paid cannot exceed Total Amount.');
        if (transactionRequired && !form.transaction_id.trim()) return triggerError('Transaction ID is required for the selected Payment Mode.');
        setSaving(true); setError('');
        try {
            const [ownerType, ownerId] = String(form.owner_id).includes(':') ? String(form.owner_id).split(':') : [form.owner_type, form.owner_id];
            const response = await api.post('/stock/allocation_update.php', { allocation_id: allocationId, owner_type: form.owner_type || ownerType, owner_id: Number(ownerId), allocation_type: form.allocation_type, allocation_date: form.allocation_date, sim_given_date: form.sim_given_date, software: form.software, total_amount: Number(form.total_amount || 0), amount_paid: Number(form.amount_paid || 0), payment_mode: form.payment_mode, transaction_id: transactionRequired ? form.transaction_id.trim() : null, notes: form.notes });
            if (!response.data.success) throw new Error(response.data.message);
            onSuccess();
        } catch (saveError) { triggerError(saveError.response?.data?.message || saveError.message || 'Unable to update allocation.'); } finally { setSaving(false); }
    };

    const ownerValue = form.owner_type && form.owner_id ? `${form.owner_type}:${form.owner_id}` : '';
    return <Modal isOpen title="Edit Stock Allocation" onClose={onClose} maxWidth="760px" footer={<><button type="button" className="btn btn-outline" onClick={onClose} disabled={saving}>Cancel</button><button type="button" className="btn btn-primary" onClick={save} disabled={loading || saving || !allocation}>{saving ? 'Saving...' : 'Save Changes'}</button></>}>
        {loading && <p>Loading allocation...</p>}
        {error && <div className="alert alert-danger">{error}</div>}
        {allocation && <div style={{ display: 'grid', gap: '1rem' }}>
            <div className="form-group"><label className="form-label">Dealer / Technician</label><SearchableDropdown options={ownerOptions} value={ownerValue} onChange={(value) => { const [ownerType, ownerId] = String(value).split(':'); update('owner_type', ownerType); update('owner_id', ownerId); }} onSearchChange={loadOwnerOptions} loading={ownerSearchLoading} placeholder="Select owner" /></div>
            <div className="form-group"><label className="form-label">Allocation Type</label><select className="form-control" value={form.allocation_type} onChange={(event) => update('allocation_type', event.target.value)}><option value="ET">ET</option><option value="dealer">Dealer</option><option value="technician">Technician</option></select></div>
            <div className="form-group"><label className="form-label">{isSim ? 'SIM Given Date' : 'Allocation Date'}</label><DateInput className="form-control" value={isSim ? form.sim_given_date : form.allocation_date} readOnly={isSim && !isSuperAdmin} onChange={(value) => update(isSim ? 'sim_given_date' : 'allocation_date', value)} allowFuture /></div>
            <div><strong>{allocation.device_id ? 'Device' : 'SIM'}:</strong> {allocation.imei_no || allocation.sim_no || '-'} {allocation.device_model ? `(${allocation.device_model})` : allocation.sim_type ? `(${allocation.sim_type})` : ''}</div>
            <div className="form-group"><label className="form-label">Software</label><SearchableDropdown options={softwareDropdownOptions} value={form.software} onChange={(value) => update('software', value)} placeholder="Select software" /></div>
            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))', gap: '0.75rem' }}><div className="form-group"><label className="form-label">Total Amount</label><input type="number" min="0" step="0.01" className="form-control" value={form.total_amount} readOnly /></div><div className="form-group"><label className="form-label">Amount Paid</label><input type="number" min="0" step="0.01" className="form-control" value={form.amount_paid} onChange={(event) => update('amount_paid', event.target.value)} /></div><div className="form-group"><label className="form-label">Pending Amount</label><input className="form-control" value={pending.toFixed(2)} readOnly /></div><div className="form-group"><label className="form-label">Payment Status</label><input className="form-control" value={status} readOnly /></div></div>
            <div className="form-group"><label className="form-label">Payment Mode</label><select className="form-control" value={form.payment_mode} onChange={(event) => update('payment_mode', event.target.value)}><option value="">Select payment mode</option>{PAYMENT_MODES.map((mode) => <option key={mode}>{mode}</option>)}</select></div>
            <div className="form-group"><label className="form-label">Transaction ID{transactionRequired ? ' *' : ''}</label><input className="form-control" type="text" inputMode="numeric" maxLength={6} pattern="[0-9]{6}" value={form.transaction_id} onChange={(event) => update('transaction_id', event.target.value.replace(/\D/g, '').slice(0, 6))} placeholder={transactionRequired ? 'Enter 6-digit transaction ID' : 'Not required for Cash'} /></div>
            <div className="form-group"><label className="form-label">Notes</label><textarea className="form-control" rows="3" value={form.notes} onChange={(event) => update('notes', event.target.value)} /></div>
            <small>Original allocation date: {formatDate(allocation.allocation_date)}</small>
        </div>}
    </Modal>;
};

export default StockAllocationEditModal;
