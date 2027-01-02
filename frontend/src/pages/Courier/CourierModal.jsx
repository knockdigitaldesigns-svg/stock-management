import { useState, useEffect, useRef } from 'react';
import api from '../../services/api';
import { useAuth } from '../../context/AuthContext';
import SearchableDropdown from '../../components/SearchableDropdown/SearchableDropdown';
import Modal from '../../components/Modal/Modal';
import DateInput from '../../components/DateInput';
import { softwareDropdownOptions } from '../../constants/software';
import { usePaymentModes } from '../../constants/paymentModes';
import { showGlobalError } from '../../context/ErrorContext';
import { getTodayDate } from '../../utils/date';
import { UserPlus, Car, Wrench, CreditCard, DollarSign, MapPin, Plus, Trash2 } from 'lucide-react';

const COURIER_CREATE_DRAFT_KEY = 'courier_create_draft';

const readCourierCreateDraft = () => {
    try {
        const savedDraft = sessionStorage.getItem(COURIER_CREATE_DRAFT_KEY);
        return savedDraft ? JSON.parse(savedDraft) : null;
    } catch (error) {
        console.error('Failed to read courier create draft', error);
        return null;
    }
};

const clearCourierCreateDraft = () => {
    try {
        sessionStorage.removeItem(COURIER_CREATE_DRAFT_KEY);
    } catch (error) {
        console.error('Failed to clear courier create draft', error);
    }
};

const isCourierAis140DeviceModel = (deviceModelName) =>
    /bharat/i.test(deviceModelName || '') && /ais\s*140/i.test(deviceModelName || '');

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

const currencyToCents = (value) => {
    const amount = String(value ?? '').trim();
    if (amount === '') return 0;
    if (!/^-?\d+(?:\.\d*)?$/.test(amount)) return null;

    const negative = amount.startsWith('-');
    const [wholeValue, fractionValue = ''] = (negative ? amount.slice(1) : amount).split('.');
    const whole = wholeValue.replace(/^0+(?=\d)/, '');
    if (whole.length > 10 || (whole.length === 10 && whole > '9999999999')) return null;
    const fraction = fractionValue.padEnd(3, '0');
    let cents = (Number(whole) * 100) + Number(fraction.slice(0, 2));
    if (Number(fraction[2]) >= 5) cents += 1;
    return negative ? -cents : cents;
};

const formatInrCents = (cents) => new Intl.NumberFormat('en-IN', {
    style: 'currency',
    currency: 'INR',
    minimumFractionDigits: 0,
    maximumFractionDigits: 2
}).format(cents / 100);

const getPaymentMismatchError = (form) => {
    const saleCents = currencyToCents(form.totalSaleAmount);
    const chargeCents = [
        form.deviceCharge,
        form.softwareCharge,
        form.technicianCharge,
        form.simCharge,
        form.courierCharge
    ].map(currencyToCents);
    if (saleCents === null || chargeCents.some((amount) => amount === null)) return '';

    const totalChargesCents = chargeCents.reduce((total, amount) => total + amount, 0);
    if (saleCents === totalChargesCents) return '';
    return `Payment amount mismatch! Payment Part 1 Total Amount (${formatInrCents(saleCents)}) must match Payment Part 2 Total Charges (${formatInrCents(totalChargesCents)}). Please correct the amounts before saving.`;
};

const initialNewCustomerForm = {
    // Step 1 - Basic Customer Information
    platform_id: '',
    username: '',
    activate_later: false,
    primary_mobile_no: '',
    secondary_mobile_no: '',
    email: '',
    location: '',
    pincode: '',

    // Step 2 - Vehicle Details
    vehicle_no: '',
    vehicle_type_id: '',
    vehicle_device_model_id: '',
    vehicle_imei_no: '',
    vehicle_sim_no_1: '',
    vehicle_sim_no_2: '',
    validity_id: '',

    // Step 3 - Installation Details
    installation_person_type: 'Direct',
    installation_person_id: '',
    installation_date: getTodayDate(),
    lead_closure_by_user_id: '',

    // Step 4 - Payment Part 1
    totalSaleAmount: '',
    payment_step4_transaction_id: '',
    payment_step4_mode: '',

    // Step 5 - Payment Part 2
    deviceCharge: '',
    softwareCharge: '',
    technicianCharge: '',
    simCharge: '',
    courierCharge: '',
    totalAmount: '',
    cashToTechnician: false,
    cashToDealer: false,
    cashToEt: false,
    amountPaid: '0',
    amountPending: '',
    paymentStatus: 'Not Paid',
    payment_step5_mode: '',
    payment_step5_transaction_id: ''
};

const calculatePaymentTotals = (form) => {
    const totalSaleAmountCents = currencyToCents(form.totalSaleAmount) || 0;
    const totalChargesCents = [
        form.deviceCharge,
        form.softwareCharge,
        form.technicianCharge,
        form.simCharge,
        form.courierCharge
    ].reduce((total, charge) => total + (currencyToCents(charge) || 0), 0);
    const totalAmountCents = totalChargesCents > 0 ? totalChargesCents : totalSaleAmountCents;
    const amountPaidCents = currencyToCents(form.amountPaid) || 0;
    const amountPendingCents = Math.max(0, totalAmountCents - amountPaidCents);
    const pendingOnly = totalChargesCents === 0 && totalSaleAmountCents > 0 && amountPaidCents <= 0 &&
        !form.payment_step4_mode && !form.payment_step4_transaction_id;
    const paymentStatus = pendingOnly
        ? 'Pending'
        : amountPaidCents <= 0
            ? 'Not Paid'
            : amountPaidCents < totalAmountCents
                ? 'Partially Paid'
                : 'Paid';

    return {
        totalAmount: totalAmountCents ? String(Number((totalAmountCents / 100).toFixed(2))) : '',
        amountPending: totalAmountCents ? String(Number((amountPendingCents / 100).toFixed(2))) : '',
        paymentStatus
    };
};

const DEFAULT_DELIVERY_STATE = 'Tamil Nadu';
const initialDeliveryAddress = {
    delivery_recipient_name: '',
    delivery_mobile_no: '',
    delivery_address_line1: '',
    delivery_address_line2: '',
    delivery_city: '',
    delivery_district: '',
    delivery_state: DEFAULT_DELIVERY_STATE,
    delivery_pincode: '',
    delivery_notes: ''
};

const initialCourierPayment = {
    payment_amount: '',
    payment_status: 'Pending',
    payment_method: '',
    payment_transaction_id: '',
    payment_date: '',
    payment_notes: ''
};

const createCourierTransactionEntry = () => ({
    request_key: globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}`,
    transaction_type: 'new',
    transaction_id: '',
    original_transaction_amount: '',
    amount: '',
    payment_mode: '',
    payment_date: getTodayDate(),
    lookup: null
});

const CourierPaymentTransactionEntries = ({
    entries,
    saving,
    paymentModes,
    onChange,
    onAdd,
    onRemove,
    onLookup
}) => (
    <div className="mt-3">
        <div className="d-flex justify-content-between align-items-center mb-2">
            <h6 className="font-weight-bold text-primary mb-0">PAYMENT PART 1 — TRANSACTIONS</h6>
            <button type="button" className="btn btn-outline-primary btn-sm" onClick={onAdd} disabled={saving}>
                <Plus size={14} /> Add Transaction
            </button>
        </div>
        {(entries || []).map((entry, entryIndex) => (
            <div key={entry.request_key} className="row align-items-end border rounded p-2 mb-2 bg-white">
                <div className="col-md-3 mb-2">
                    <label className="form-label small">Type</label>
                    <select className="form-control" value={entry.transaction_type} onChange={(event) => onChange(entryIndex, 'transaction_type', event.target.value)} disabled={saving}>
                        <option value="new">New Transaction</option>
                        <option value="existing">Existing Transaction</option>
                        <option value="none">Cash / No Transaction ID</option>
                    </select>
                </div>
                <div className="col-md-3 mb-2">
                    <label className="form-label small">Transaction ID</label>
                    <input className="form-control" value={entry.transaction_id} onChange={(event) => onChange(entryIndex, 'transaction_id', event.target.value.replace(/\D/g, '').slice(0, 6))} onBlur={() => onLookup(entryIndex)} disabled={saving || entry.transaction_type === 'none'} maxLength={6} inputMode="numeric" />
                </div>
                {entry.transaction_type === 'new' && (
                    <div className="col-md-2 mb-2">
                        <label className="form-label small">Original Amount</label>
                        <input type="number" min="0" step="0.01" className="form-control" value={entry.original_transaction_amount} onChange={(event) => onChange(entryIndex, 'original_transaction_amount', event.target.value)} disabled={saving} />
                    </div>
                )}
                <div className="col-md-2 mb-2">
                    <label className="form-label small">Allocation Amount</label>
                    <input type="number" min="0" step="0.01" className="form-control" value={entry.amount} onChange={(event) => onChange(entryIndex, 'amount', event.target.value)} disabled={saving || (entry.transaction_type === 'existing' && Number(entry.lookup?.available_balance) <= 0)} />
                </div>
                <div className="col-md-2 mb-2">
                    <label className="form-label small">Payment Mode</label>
                    <select className="form-control" value={entry.payment_mode} onChange={(event) => onChange(entryIndex, 'payment_mode', event.target.value)} disabled={saving}>
                        <option value="">Select Mode</option>
                        {paymentModes.map((mode) => <option key={mode} value={mode}>{mode}</option>)}
                    </select>
                </div>
                <div className="col-md-2 mb-2">
                    <label className="form-label small">Payment Date</label>
                    <DateInput className="form-control" value={entry.payment_date} onChange={(value) => onChange(entryIndex, 'payment_date', value)} disabled={saving} allowFuture={false} />
                </div>
                <div className="col-md-1 mb-2">
                    <button type="button" className="btn btn-outline-danger" onClick={() => onRemove(entryIndex)} disabled={saving || entries.length <= 1} aria-label="Remove transaction">
                        <Trash2 size={15} />
                    </button>
                </div>
            </div>
        ))}
    </div>
);

const getTransactionAllocationTotal = (entries) => {
    const totalCents = entries.reduce(
        (total, entry) => total + (currencyToCents(entry.amount) || 0),
        0
    );
    return (totalCents / 100).toFixed(2);
};

const createCourierVehicleForm = (vehicle = {}) => {
    const transactionEntries = Array.isArray(vehicle.payment_part2?.transaction_entries)
        ? vehicle.payment_part2.transaction_entries.map((entry) => ({
            ...createCourierTransactionEntry(),
            ...entry,
            request_key: entry.request_key || createCourierTransactionEntry().request_key,
            payment_date: entry.payment_date || getTodayDate(),
            original_transaction_amount: entry.original_transaction_amount
                ?? entry.originalTransactionAmount
                ?? (entry.transaction_type === 'new' ? entry.amount : '')
        }))
        : [createCourierTransactionEntry()];
    const transactionTotal = transactionEntries.reduce(
        (total, entry) => total + (Number(entry.amount) || 0),
        0
    );

    return {
        vehicle_record_id: vehicle.vehicle_record_id || vehicle.id || null,
        vehicle_no: vehicle.vehicle_no || '',
        vehicle_type_id: vehicle.vehicle_type_id ? String(vehicle.vehicle_type_id) : '',
        device_model_id: vehicle.device_model_id ? String(vehicle.device_model_id) : '',
        imei_no: vehicle.imei_no || '',
        sim_no_1: vehicle.sim_no_1 || '',
        sim_no_2: vehicle.sim_no_2 || '',
        validity_id: vehicle.validity_id ? String(vehicle.validity_id) : '',
        installation_person_type: vehicle.installation?.installation_person_type || vehicle.installation_person_type || 'Direct',
        installation_person_id: vehicle.installation?.installation_person_id
            ? String(vehicle.installation.installation_person_id)
            : vehicle.installation_person_id ? String(vehicle.installation_person_id) : '',
        installation_date: vehicle.installation?.installation_date || vehicle.installation_date || getTodayDate(),
        lead_closure_by_user_id: vehicle.installation?.lead_closure_by_user_id
            ? String(vehicle.installation.lead_closure_by_user_id)
            : vehicle.lead_closure_by_user_id ? String(vehicle.lead_closure_by_user_id) : '',
        lead_closure_by_name: vehicle.installation?.lead_closure_by_name
            || vehicle.lead_closure_by_name
            || '',
        totalSaleAmount: vehicle.payment_part1?.total_sale_amount
            ?? vehicle.payment_part1?.totalSaleAmount
            ?? vehicle.totalSaleAmount
            ?? '',
        deviceCharge: vehicle.payment_part2?.device_charge
            ?? vehicle.payment_part2?.deviceCharge
            ?? vehicle.deviceCharge
            ?? '',
        softwareCharge: vehicle.payment_part2?.software_charge
            ?? vehicle.payment_part2?.softwareCharge
            ?? vehicle.softwareCharge
            ?? '',
        technicianCharge: vehicle.payment_part2?.technician_charge
            ?? vehicle.payment_part2?.technicianCharge
            ?? vehicle.technicianCharge
            ?? '',
        simCharge: vehicle.payment_part2?.sim_charge
            ?? vehicle.payment_part2?.simCharge
            ?? vehicle.simCharge
            ?? '',
        courierCharge: vehicle.payment_part2?.courier_charge
            ?? vehicle.payment_part2?.courierCharge
            ?? vehicle.courierCharge
            ?? '',
        replacementPaymentMode: vehicle.payment_part1?.payment_mode
            ?? vehicle.payment_part2?.payment_mode
            ?? vehicle.replacementPaymentMode
            ?? '',
        replacementTransactionId: vehicle.payment_part1?.transaction_id
            ?? vehicle.payment_part2?.transaction_id
            ?? vehicle.replacementTransactionId
            ?? '',
        replacementPaymentDate: vehicle.payment_part1?.payment_date
            ?? vehicle.payment_part2?.payment_date
            ?? vehicle.replacementPaymentDate
            ?? '',
        amountPaid: String(
            vehicle.payment_part2?.amount_paid
            ?? vehicle.payment_part2?.amountPaid
            ?? transactionTotal
        ),
        transaction_entries: transactionEntries
    };
};

const getCourierVehiclePaymentTotals = (vehicle) => {
    const totalAmount = calculatePaymentTotals(vehicle).totalAmount;
    const amountPaid = Number(vehicle.amountPaid) || 0;
    const total = Number(totalAmount) || 0;
    return {
        totalAmount: total,
        amountPaid,
        amountPending: Math.max(0, total - amountPaid),
        paymentStatus: amountPaid <= 0
            ? 'Pending'
            : amountPaid < total
                ? 'Partially Paid'
                : 'Paid'
    };
};

const CourierVehicleWorkflow = ({
    vehicle,
    index,
    saving,
    isCreatingNewCustomer,
    vehicleTypesList,
    deviceModels,
    validitiesList,
    techniciansList,
    dealersList,
    closureUsersList,
    currentUserId,
    currentUserName,
    isEmployeeRole,
    disableVehicleIdentifiers,
    isReplacementCourier,
    replacementSubmitterName,
    paymentModes,
    onChange,
    onTransactionChange,
    onAddTransaction,
    onRemoveTransaction,
    onLookupTransaction
}) => {
    const totals = getCourierVehiclePaymentTotals(vehicle);
    const update = (field, value) => onChange(index, field, value);
    const selectedDeviceModel = deviceModels.find(
        (item) => String(item.id) === String(vehicle.device_model_id)
    );
    const simRequired = !isCourierAis140DeviceModel(selectedDeviceModel?.name);

    return (
        <div className="card p-3 mb-3 border shadow-sm" style={{ backgroundColor: '#f8fafc', borderColor: '#cbd5e1' }}>
            <h6 className="font-weight-bold text-primary mb-3">VEHICLE {index + 1}</h6>
            <div className="row">
                <div className="col-md-6 mb-3">
                    <label className="form-label small font-weight-bold">Vehicle No *</label>
                    <input className="form-control" value={vehicle.vehicle_no} onChange={(event) => update('vehicle_no', event.target.value)} disabled={saving} />
                </div>
                <div className="col-md-6 mb-3">
                    <label className="form-label small font-weight-bold">Vehicle Type *</label>
                    <select className="form-control" value={vehicle.vehicle_type_id} onChange={(event) => update('vehicle_type_id', event.target.value)} disabled={saving}>
                        <option value="">Select Vehicle Type</option>
                        {vehicleTypesList.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
                    </select>
                </div>
                <div className="col-md-6 mb-3">
                    <label className="form-label small font-weight-bold">Device Model *</label>
                    <select className="form-control" value={vehicle.device_model_id} onChange={(event) => update('device_model_id', event.target.value)} disabled={saving}>
                        <option value="">Select Device Model</option>
                        {deviceModels.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
                    </select>
                </div>
                <div className="col-md-6 mb-3">
                    <label className="form-label small font-weight-bold">IMEI No *</label>
                    <input className="form-control" value={vehicle.imei_no} onChange={(event) => update('imei_no', event.target.value.replace(/\D/g, '').slice(0, 15))} maxLength={15} disabled={saving || disableVehicleIdentifiers} />
                </div>
                <div className="col-md-6 mb-3">
                    <label className="form-label small font-weight-bold">
                        SIM No 1 {simRequired ? '*' : '(Optional)'}
                    </label>
                    <input className="form-control" value={vehicle.sim_no_1} onChange={(event) => update('sim_no_1', event.target.value.replace(/\D/g, '').slice(0, 13))} disabled={saving || disableVehicleIdentifiers} />
                </div>
                <div className="col-md-6 mb-3">
                    <label className="form-label small font-weight-bold">SIM No 2</label>
                    <input className="form-control" value={vehicle.sim_no_2} onChange={(event) => update('sim_no_2', event.target.value.replace(/\D/g, '').slice(0, 13))} disabled={saving || disableVehicleIdentifiers} />
                </div>
                <div className="col-md-6 mb-3">
                    <label className="form-label small font-weight-bold">Validity *</label>
                    <select className="form-control" value={vehicle.validity_id} onChange={(event) => update('validity_id', event.target.value)} disabled={saving}>
                        <option value="">Select Validity</option>
                        {validitiesList.map((item) => <option key={item.id} value={item.id}>{item.label}</option>)}
                    </select>
                </div>
            </div>

            <h6 className="font-weight-bold text-primary mt-2 mb-3">INSTALLATION DETAILS</h6>
            <div className="row">
                <div className="col-md-6 mb-3">
                    <label className="form-label small font-weight-bold">Installation Type</label>
                    <select
                        className="form-control"
                        value={isCreatingNewCustomer || isReplacementCourier ? 'Direct' : vehicle.installation_person_type}
                        onChange={(event) => update('installation_person_type', event.target.value)}
                        disabled={saving || isCreatingNewCustomer || isReplacementCourier}
                    >
                        <option value="Direct">Direct</option>
                        {!isCreatingNewCustomer && !isReplacementCourier && <option value="Technician">Technician</option>}
                        {!isCreatingNewCustomer && !isReplacementCourier && <option value="Onsite Dealer">Onsite Dealer</option>}
                        {!isCreatingNewCustomer && !isReplacementCourier && <option value="Offsite Dealer">Offsite Dealer</option>}
                    </select>
                </div>
                {!isCreatingNewCustomer && vehicle.installation_person_type !== 'Direct' && (
                    <div className="col-md-6 mb-3">
                        <label className="form-label small font-weight-bold">Installation Person *</label>
                        <select className="form-control" value={vehicle.installation_person_id} onChange={(event) => update('installation_person_id', event.target.value)} disabled={saving}>
                            <option value="">Select Person</option>
                            {(vehicle.installation_person_type === 'Technician'
                                ? techniciansList.map((person) => ({ id: person.id, name: person.technician_name }))
                                : dealersList.filter((person) => String(person.installation_status || '').toLowerCase() ===
                                    (vehicle.installation_person_type === 'Onsite Dealer' ? 'onsite' : 'offsite'))
                                    .map((person) => ({ id: person.id, name: person.dealer_name }))
                            ).map((person) => <option key={person.id} value={person.id}>{person.name}</option>)}
                        </select>
                    </div>
                )}
                <div className="col-md-6 mb-3">
                    <label className="form-label small font-weight-bold">Installation Date *</label>
                    <DateInput className="form-control" value={vehicle.installation_date} onChange={(value) => update('installation_date', value)} disabled={saving || isReplacementCourier} />
                </div>
                <div className="col-md-6 mb-3">
                    <label className="form-label small font-weight-bold">Lead Closure By</label>
                    <select
                        className="form-control"
                        value={isEmployeeRole ? String(currentUserId || '') : vehicle.lead_closure_by_user_id}
                        onChange={(event) => update('lead_closure_by_user_id', event.target.value)}
                        disabled={saving || isEmployeeRole || isReplacementCourier}
                    >
                        <option value="">Select User</option>
                        {isReplacementCourier && vehicle.lead_closure_by_user_id && replacementSubmitterName && (
                            <option value={vehicle.lead_closure_by_user_id}>{replacementSubmitterName}</option>
                        )}
                        {isEmployeeRole && currentUserId && !closureUsersList.some((item) => String(item.id) === String(currentUserId)) && (
                            <option value={currentUserId}>{currentUserName}</option>
                        )}
                        {closureUsersList.map((item) => <option key={item.id} value={item.id}>{item.employee_name || item.username}</option>)}
                    </select>
                </div>
            </div>

            <h6 className="font-weight-bold text-primary mt-2 mb-3">PAYMENT PART 1 — TRANSACTIONS</h6>
            <div className="form-group">
                <label className="form-label small font-weight-bold">Total Sale Amount *</label>
                <input type="number" min="0" step="0.01" className="form-control" value={vehicle.totalSaleAmount} onChange={(event) => update('totalSaleAmount', event.target.value)} disabled={saving || isReplacementCourier} />
            </div>
            {isReplacementCourier ? (
                <div className="row">
                    <div className="col-md-4 mb-3">
                        <label className="form-label small font-weight-bold">Payment Mode</label>
                        <input className="form-control" value={vehicle.replacementPaymentMode || '-'} readOnly />
                    </div>
                    <div className="col-md-4 mb-3">
                        <label className="form-label small font-weight-bold">Transaction ID</label>
                        <input className="form-control" value={vehicle.replacementTransactionId || '-'} readOnly />
                    </div>
                    <div className="col-md-4 mb-3">
                        <label className="form-label small font-weight-bold">Payment Date</label>
                        <input className="form-control" value={vehicle.replacementPaymentDate || '-'} readOnly />
                    </div>
                </div>
            ) : <>
            {(vehicle.transaction_entries || []).map((entry, entryIndex) => (
                <div key={entry.request_key} className="row align-items-end border rounded p-2 mb-2 bg-white">
                    <div className="col-md-1 mb-2">
                        <label className="form-label small">Type</label>
                        <select className="form-control" value={entry.transaction_type} onChange={(event) => onTransactionChange(index, entryIndex, 'transaction_type', event.target.value)} disabled={saving}>
                            <option value="new">New Transaction</option>
                            <option value="existing">Existing Transaction</option>
                            <option value="none">Cash / No Transaction ID</option>
                        </select>
                    </div>
                    <div className="col-md-2 mb-2">
                        <label className="form-label small">Transaction ID</label>
                        <input className="form-control" value={entry.transaction_id} onChange={(event) => onTransactionChange(index, entryIndex, 'transaction_id', event.target.value.replace(/\D/g, '').slice(0, 6))} onBlur={() => onLookupTransaction(index, entryIndex)} disabled={saving || entry.transaction_type === 'none'} maxLength={6} inputMode="numeric" />
                    </div>
                    {entry.transaction_type === 'new' && (
                        <div className="col-md-2 mb-2">
                            <label className="form-label small">Original Amount</label>
                            <input
                                type="number"
                                min="0"
                                step="0.01"
                                className="form-control"
                                value={entry.original_transaction_amount}
                                onChange={(event) => onTransactionChange(index, entryIndex, 'original_transaction_amount', event.target.value)}
                                disabled={saving}
                            />
                        </div>
                    )}
                    <div className="col-md-2 mb-2">
                        <label className="form-label small">Allocation Amount</label>
                        <input type="number" min="0" step="0.01" className="form-control" value={entry.amount} onChange={(event) => onTransactionChange(index, entryIndex, 'amount', event.target.value)} disabled={saving || (entry.transaction_type === 'existing' && Number(entry.lookup?.available_balance) <= 0)} />
                    </div>
                    <div className="col-md-2 mb-2">
                        <label className="form-label small">Payment Mode</label>
                        <select className="form-control" value={entry.payment_mode} onChange={(event) => onTransactionChange(index, entryIndex, 'payment_mode', event.target.value)} disabled={saving}>
                            <option value="">Select Mode</option>
                            {paymentModes.map((mode) => <option key={mode} value={mode}>{mode}</option>)}
                        </select>
                    </div>
                    <div className="col-md-2 mb-2">
                        <label className="form-label small">Payment Date</label>
                        <DateInput className="form-control" value={entry.payment_date} onChange={(value) => onTransactionChange(index, entryIndex, 'payment_date', value)} disabled={saving} />
                    </div>
                    <div className="col-md-1 mb-2 d-flex gap-2">
                        <button type="button" className="btn btn-outline-danger" onClick={() => onRemoveTransaction(index, entryIndex)} disabled={saving || vehicle.transaction_entries.length <= 1} aria-label="Remove transaction">
                            <Trash2 size={16} />
                        </button>
                    </div>
                    {entry.lookup && entry.transaction_type === 'existing' && (
                        <div className="col-12 small text-muted">
                            Original: ₹{Number(entry.lookup.original_amount).toFixed(2)} · Allocated: ₹{Number(entry.lookup.already_allocated).toFixed(2)} · Available: ₹{Number(entry.lookup.available_balance).toFixed(2)}
                        </div>
                    )}
                </div>
            ))}
            <button type="button" className="btn btn-outline-primary btn-sm mb-3" onClick={() => onAddTransaction(index)} disabled={saving}>
                <Plus size={15} /> Add Transaction ID
            </button>
            </>}

            <h6 className="font-weight-bold text-primary mt-2 mb-3">PAYMENT PART 2 — CHARGES</h6>
            <div className="row">
                {[
                    ['Device Charge', 'deviceCharge'],
                    ['Technician Charge', 'technicianCharge'],
                    ['SIM Charge', 'simCharge'],
                    ['Software Charge', 'softwareCharge'],
                    ['Courier Charge', 'courierCharge']
                ].map(([label, field]) => (
                    <div className="col-md-4 mb-3" key={field}>
                        <label className="form-label small font-weight-bold">{label}</label>
                        <input type="number" min="0" step="0.01" className="form-control" value={vehicle[field]} onChange={(event) => update(field, event.target.value)} disabled={saving || isReplacementCourier} />
                    </div>
                ))}
                <div className="col-md-4 mb-3"><strong>Total Amount</strong><div>₹{totals.totalAmount.toFixed(2)}</div></div>
                <div className="col-md-4 mb-3">
                    <label className="form-label small font-weight-bold">Amount Paid</label>
                    <input
                        type="number"
                        min="0"
                        max={totals.totalAmount}
                        step="0.01"
                        className="form-control"
                        value={vehicle.amountPaid}
                        onChange={(event) => update('amountPaid', event.target.value)}
                        disabled={saving || isReplacementCourier}
                    />
                    <small className="text-muted">Must match the transaction allocations.</small>
                </div>
                <div className="col-md-4 mb-3"><strong>Amount Pending</strong><div>₹{totals.amountPending.toFixed(2)}</div></div>
                <div className="col-md-4 mb-3"><strong>Payment Status</strong><div>{totals.paymentStatus}</div></div>
            </div>
        </div>
    );
};

const CourierModal = ({ isOpen, onClose, onSuccess, editData = null, activateLaterEdit = false }) => {
    const PAYMENT_MODES = usePaymentModes();
    const { currentUser } = useAuth();
    const isEdit = Boolean(editData);
    const currentUserRole = typeof currentUser?.role === 'string'
        ? currentUser.role
        : currentUser?.role?.name || currentUser?.role_name || '';
    const normalizedCurrentUserRole = String(currentUserRole).trim().toLowerCase().replace(/[^a-z0-9]/g, '');
    const isEmployeeRole = ['employee', 'tl'].includes(normalizedCurrentUserRole);
    const currentUserId = Number(currentUser?.id || currentUser?.user_id || 0);
    const currentUserName = currentUser?.employee_name || currentUser?.username || 'Current User';

    const personOptions = isEmployeeRole
        ? [{ value: 'Customer', label: 'Existing Customer' }]
        : [
            { value: 'Dealer', label: 'Dealer' },
            { value: 'Technician', label: 'Technician' },
            { value: 'Customer', label: 'Existing Customer' }
        ];

    const assetTypeOptions = [
        { value: 'device', label: 'Device' },
        { value: 'sim', label: 'SIM' },
        { value: 'both', label: 'Both Devices & SIMs' }
    ];

    // Form State
    const [courierToPerson, setCourierToPerson] = useState(isEmployeeRole && !isEdit ? 'Customer' : 'Dealer');
    const [selectedDealer, setSelectedDealer]   = useState('');
    const [selectedTechnician, setSelectedTechnician] = useState('');
    const [selectedCustomer, setSelectedCustomer] = useState('');
    const [assetType, setAssetType]             = useState('device');

    // New Customer Form State
    const [newCustomerForm, setNewCustomerForm] = useState(initialNewCustomerForm);
    const [vehicleCount, setVehicleCount] = useState(1);
    const [vehicleForms, setVehicleForms] = useState([createCourierVehicleForm()]);
    const [existingCustomerVehicles, setExistingCustomerVehicles] = useState([]);

    // Device Fields
    const [deviceCount, setDeviceCount]         = useState(1);
    const [deviceRows, setDeviceRows]           = useState([
        { id: 1, device_model_id: '', device_id: '', vehicle_index: 0 }
    ]);
    
    // SIM Fields
    const [simCount, setSimCount]               = useState(1);
    const [simRows, setSimRows]                 = useState([
        { id: 1, sim_type: '', sim_id: '', voice_sim: false, vehicle_index: 0 }
    ]);

    // Shared / Metadata Fields
    const [software, setSoftware]               = useState('');
    const [courierDate, setCourierDate]         = useState(getTodayDate());
    const [notes, setNotes]                     = useState('');
    const [deliveryAddress, setDeliveryAddress] = useState(initialDeliveryAddress);
    const [sameAsCustomerDetailsAddress, setSameAsCustomerDetailsAddress] = useState(false);
    const [paymentDetails, setPaymentDetails]   = useState(initialCourierPayment);
    const [paymentTransactions, setPaymentTransactions] = useState([createCourierTransactionEntry()]);

    // Available Stock & Dropdowns Data
    const [dealersList, setDealersList]         = useState([]);
    const [techniciansList, setTechniciansList] = useState([]);
    const [customersList, setCustomersList]     = useState([]);
    const [customerLookupLoading, setCustomerLookupLoading] = useState(false);
    const customerSearchTimeoutRef = useRef(null);
    const customerSearchRequestRef = useRef(0);
    const [deviceModels, setDeviceModels]       = useState([]);
    const [allAvailableImeis, setAllAvailableImeis] = useState([]);
    const [simTypesList, setSimTypesList]       = useState([]);
    const [allAvailableSims, setAllAvailableSims]   = useState([]);
    
    // Master data for new customer flow
    const [platformsList, setPlatformsList]     = useState([]);
    const [vehicleTypesList, setVehicleTypesList] = useState([]);
    const [validitiesList, setValiditiesList]   = useState([]);
    const [closureUsersList, setClosureUsersList] = useState([]);
    const [saleAmountsList, setSaleAmountsList] = useState([]);
    
    const [loadingStock, setLoadingStock]       = useState(false);
    const [saving, setSaving]                   = useState(false);
    const [error, setError]                     = useState('');
    const [draftHydrated, setDraftHydrated]     = useState(false);
    const courierFormRef = useRef(null);

    const isCreatingNewCustomer = (courierToPerson === 'Customer' && selectedCustomer === '__create_new__');
    const isExistingCustomer = courierToPerson === 'Customer' && selectedCustomer && selectedCustomer !== '__create_new__';
    let isReplacementCourierEdit = false;
    let replacementSubmitterName = '';
    if (isEdit) {
        try {
            const editWorkflow = typeof editData.new_customer_data === 'string'
                ? JSON.parse(editData.new_customer_data || '{}')
                : (editData.new_customer_data || {});
            isReplacementCourierEdit = editWorkflow.source === 'customer_vehicle_replacement';
            replacementSubmitterName = editWorkflow.replacement?.submitted_by_name
                || editWorkflow.replacement_display?.['Lead Closure By']
                || '';
        } catch {
            isReplacementCourierEdit = false;
        }
    }
    const showCustomerWorkflowSections = isCreatingNewCustomer || isExistingCustomer;
    const showPaymentWorkflowSections = showCustomerWorkflowSections ||
        courierToPerson === 'Dealer' || courierToPerson === 'Technician';
    const selectedCustomerDetails = customersList.find((customer) => String(customer.id) === String(selectedCustomer));
    const paymentMismatchError = showCustomerWorkflowSections
        ? vehicleForms.map(getPaymentMismatchError).find(Boolean) || ''
        : getPaymentMismatchError(newCustomerForm);

    const triggerError = (msg) => {
        setError(msg);
        showGlobalError(msg);
    };

    const getCustomerDetailsAddress = () => {
        if (isCreatingNewCustomer) {
            return {
                delivery_city: newCustomerForm.location.trim(),
                delivery_pincode: newCustomerForm.pincode.trim()
            };
        }

        const customer = customersList.find((item) => String(item.id) === String(selectedCustomer));
        return {
            delivery_city: customer?.location || '',
            delivery_pincode: customer?.pincode || ''
        };
    };

    const getSoftwarePlatformId = () => {
        const matchingPlatform = platformsList.find(
            (platform) => String(platform.name || '').trim() === String(software || '').trim()
        );
        return matchingPlatform?.id || '';
    };

    const getSelectedPlatformId = () => {
        if (isCreatingNewCustomer) {
            return newCustomerForm.platform_id ? Number(newCustomerForm.platform_id) : 0;
        }
        return selectedCustomerDetails?.platform_id ? Number(selectedCustomerDetails.platform_id) : 0;
    };

    const updateDeliveryAddress = (event) => {
        const { name, value } = event.target;
        setDeliveryAddress((previous) => ({ ...previous, [name]: value }));
    };

    const handleSameAsCustomerDetailsAddressChange = (event) => {
        const checked = event.target.checked;
        setSameAsCustomerDetailsAddress(checked);
        if (checked) {
            setDeliveryAddress((previous) => ({
                ...previous,
                ...getCustomerDetailsAddress()
            }));
        }
    };

    const populateDeliveryAddress = (type, id) => {
        const person = type === 'Dealer'
            ? dealersList.find((item) => String(item.id) === String(id))
            : type === 'Technician'
                ? techniciansList.find((item) => String(item.id) === String(id))
                : customersList.find((item) => String(item.id) === String(id));
        if (!person) {
            setDeliveryAddress(initialDeliveryAddress);
            setSameAsCustomerDetailsAddress(false);
            return;
        }
        setDeliveryAddress({
            ...initialDeliveryAddress,
            delivery_recipient_name: person.dealer_name || person.technician_name || person.username || '',
            delivery_mobile_no: person.mobile_no || '',
            delivery_address_line1: person.delivery_address_line1 || '',
            delivery_address_line2: person.delivery_address_line2 || '',
            delivery_city: person.delivery_city || person.location || '',
            delivery_district: person.delivery_district || '',
            delivery_state: person.delivery_state || DEFAULT_DELIVERY_STATE,
            delivery_pincode: person.delivery_pincode || person.pincode || ''
        });
        setSameAsCustomerDetailsAddress(
            type === 'Customer' && Boolean(person.location || person.pincode)
        );
    };

    const handleCustomerSelection = async (value) => {
        setSelectedCustomer(value);
        setExistingCustomerVehicles([]);
        if (value === '__create_new__') {
            setNewCustomerForm(initialNewCustomerForm);
            setVehicleCount(1);
            setVehicleForms([createCourierVehicleForm()]);
            setDeliveryAddress({
                ...initialDeliveryAddress,
                delivery_city: '',
                delivery_pincode: ''
            });
            setSameAsCustomerDetailsAddress(true);
            return;
        }

        const customer = customersList.find((item) => String(item.id) === String(value));
        if (!customer) {
            setNewCustomerForm(initialNewCustomerForm);
            setVehicleCount(1);
            setVehicleForms([createCourierVehicleForm()]);
            setDeliveryAddress(initialDeliveryAddress);
            setSameAsCustomerDetailsAddress(false);
            return;
        }

        setNewCustomerForm({
            ...initialNewCustomerForm,
            platform_id: customer.platform_id ? String(customer.platform_id) : '',
            username: customer.username || '',
            primary_mobile_no: customer.mobile_no || '',
            secondary_mobile_no: customer.secondary_mobile_no || '',
            email: customer.email || '',
            location: customer.location || '',
            pincode: customer.pincode || '',
            installation_person_type: 'Direct'
        });
        setVehicleCount(1);
        setVehicleForms([createCourierVehicleForm()]);
        populateDeliveryAddress('Customer', value);
        try {
            const response = await api.get(`/courier/customer_lookup.php?customer_id=${encodeURIComponent(value)}`);
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Failed to load the selected customer details.');
            }
            const details = response.data?.data || {};
            setExistingCustomerVehicles(Array.isArray(details.vehicles) ? details.vehicles : []);
        } catch (requestError) {
            triggerError(requestError.response?.data?.message || requestError.message || 'Failed to load the selected customer details.');
        }
    };

    const handleRecipientTypeChange = (type) => {
        setCourierToPerson(type);
        setSelectedDealer('');
        setSelectedTechnician('');
        setSelectedCustomer('');
        setExistingCustomerVehicles([]);
        setVehicleCount(1);
        setVehicleForms([createCourierVehicleForm()]);
        setDeliveryAddress(initialDeliveryAddress);
        setSameAsCustomerDetailsAddress(false);
    };

    const handleVehicleCountChange = (value) => {
        const digits = String(value).replace(/\D/g, '');
        setVehicleCount(digits);
        const count = Number(digits);
        if (!Number.isSafeInteger(count) || count < 1) return;
        setVehicleForms((previous) => {
            if (previous.length === count) return previous;
            if (count < previous.length) return previous.slice(0, count);
            return [
                ...previous,
                ...Array.from({ length: count - previous.length }, () => createCourierVehicleForm())
            ];
        });
    };

    const handleVehicleChange = (vehicleIndex, field, value) => {
        setVehicleForms((previous) => previous.map((vehicle, index) => (
            index === vehicleIndex ? { ...vehicle, [field]: value } : vehicle
        )));
        setError('');
    };

    const handlePaymentTransactionChange = (entryIndex, field, value) => {
        setPaymentTransactions((previous) => {
            const nextEntries = previous.map((entry, index) => (
                index === entryIndex
                    ? {
                        ...entry,
                        [field]: value,
                        ...(field === 'transaction_type'
                            ? {
                                lookup: null,
                                original_transaction_amount: value === 'new' ? '' : null
                            }
                            : field === 'transaction_id'
                                ? { lookup: null }
                                : field === 'amount' && entry.transaction_type === 'new' && !entry.original_transaction_amount
                                    ? { original_transaction_amount: value }
                                    : {})
                    }
                    : entry
            ));
            setNewCustomerForm((current) => {
                const updated = {
                    ...current,
                    amountPaid: getTransactionAllocationTotal(nextEntries)
                };
                return { ...updated, ...calculatePaymentTotals(updated) };
            });
            return nextEntries;
        });
        setError('');
    };

    const addPaymentTransaction = () => {
        setPaymentTransactions((previous) => [...previous, createCourierTransactionEntry()]);
    };

    const removePaymentTransaction = (entryIndex) => {
        setPaymentTransactions((previous) => {
            const nextEntries = previous.length <= 1
                ? previous
                : previous.filter((_, index) => index !== entryIndex);
            setNewCustomerForm((current) => {
                const updated = {
                    ...current,
                    amountPaid: getTransactionAllocationTotal(nextEntries)
                };
                return { ...updated, ...calculatePaymentTotals(updated) };
            });
            return nextEntries;
        });
    };

    const lookupPaymentTransaction = async (entryIndex) => {
        const entry = paymentTransactions[entryIndex];
        if (!entry || entry.transaction_type !== 'existing' || !entry.transaction_id) return;
        if (!/^\d{6}$/.test(entry.transaction_id)) {
            handlePaymentTransactionChange(entryIndex, 'lookup', null);
            return;
        }
        try {
            const response = await api.get(`/courier/lookup_transaction.php?transaction_id=${encodeURIComponent(entry.transaction_id)}`);
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Transaction could not be found.');
            }
            const transaction = response.data?.data || {};
            setPaymentTransactions((previous) => previous.map((currentEntry, index) => (
                index === entryIndex && currentEntry.transaction_id === entry.transaction_id
                    ? {
                        ...currentEntry,
                        lookup: transaction,
                        original_transaction_amount: transaction.original_amount,
                        payment_mode: currentEntry.payment_mode || transaction.payment_mode || ''
                    }
                    : currentEntry
            )));
        } catch (requestError) {
            handlePaymentTransactionChange(entryIndex, 'lookup', null);
            triggerError(requestError.response?.data?.message || requestError.message || 'Transaction could not be found.');
        }
    };

    const handleVehicleTransactionChange = (vehicleIndex, entryIndex, field, value) => {
        setVehicleForms((previous) => previous.map((vehicle, index) => {
            if (index !== vehicleIndex) return vehicle;
            const transactionEntries = vehicle.transaction_entries.map((entry, currentEntryIndex) => (
                currentEntryIndex === entryIndex
                    ? {
                        ...entry,
                        [field]: value,
                        ...(field === 'transaction_type'
                            ? {
                                lookup: null,
                                original_transaction_amount: value === 'new' ? '' : null
                            }
                            : field === 'transaction_id'
                                ? { lookup: null }
                                : field === 'amount' &&
                                    entry.transaction_type === 'new' &&
                                    !entry.original_transaction_amount
                                    ? { original_transaction_amount: value }
                                    : {})
                    }
                    : entry
            ));
            return {
                ...vehicle,
                transaction_entries: transactionEntries,
                amountPaid: getTransactionAllocationTotal(transactionEntries)
            };
        }));
        setError('');
    };

    const addVehicleTransaction = (vehicleIndex) => {
        setVehicleForms((previous) => previous.map((vehicle, index) => (
            index === vehicleIndex
                ? {
                    ...vehicle,
                    transaction_entries: [...vehicle.transaction_entries, createCourierTransactionEntry()],
                    amountPaid: getTransactionAllocationTotal(vehicle.transaction_entries)
                }
                : vehicle
        )));
    };

    const removeVehicleTransaction = (vehicleIndex, entryIndex) => {
        setVehicleForms((previous) => previous.map((vehicle, index) => {
            if (index !== vehicleIndex || vehicle.transaction_entries.length <= 1) return vehicle;
            const transactionEntries = vehicle.transaction_entries.filter(
                (_, currentIndex) => currentIndex !== entryIndex
            );
            return {
                ...vehicle,
                transaction_entries: transactionEntries,
                amountPaid: getTransactionAllocationTotal(transactionEntries)
            };
        }));
    };

    const lookupVehicleTransaction = async (vehicleIndex, entryIndex) => {
        const entry = vehicleForms[vehicleIndex]?.transaction_entries?.[entryIndex];
        if (!entry || entry.transaction_type !== 'existing' || !entry.transaction_id) return;
        if (!/^\d{6}$/.test(entry.transaction_id)) {
            handleVehicleTransactionChange(vehicleIndex, entryIndex, 'lookup', null);
            return;
        }
        try {
            const response = await api.get(`/courier/lookup_transaction.php?transaction_id=${encodeURIComponent(entry.transaction_id)}`);
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Transaction could not be found.');
            }
            const transaction = response.data?.data || {};
            setVehicleForms((previous) => previous.map((vehicle, index) => index === vehicleIndex
                ? {
                    ...vehicle,
                    transaction_entries: vehicle.transaction_entries.map((currentEntry, currentEntryIndex) => (
                        currentEntryIndex === entryIndex && currentEntry.transaction_id === entry.transaction_id
                            ? {
                                ...currentEntry,
                                lookup: transaction,
                                original_transaction_amount: transaction.original_amount,
                                amount: currentEntry.amount || '',
                                payment_mode: currentEntry.payment_mode || transaction.payment_mode || ''
                            }
                            : currentEntry
                    ))
                }
                : vehicle
            ));
        } catch (requestError) {
            handleVehicleTransactionChange(vehicleIndex, entryIndex, 'lookup', null);
            triggerError(requestError.response?.data?.message || requestError.message || 'Transaction could not be found.');
        }
    };

    const handleNewCustomerChange = (e) => {
        const { name, value, type, checked } = e.target;
        let val = type === 'checkbox' ? checked : value;

        if (name === 'primary_mobile_no' || name === 'secondary_mobile_no') {
            val = String(value).replace(/\D/g, '').slice(0, 10);
        }
        if (name === 'pincode') {
            val = String(value).replace(/\D/g, '').slice(0, 6);
        }
        if (name === 'payment_step4_transaction_id' || name === 'payment_step5_transaction_id') {
            val = String(value).replace(/\D/g, '').slice(0, 6);
        }
        if (name === 'username') {
            val = String(value).replace(/\s/g, '').slice(0, 100);
        }

        setNewCustomerForm((prev) => {
            const updated = { ...prev, [name]: val };
            if (name === 'payment_step4_mode') updated.payment_step5_mode = val;
            if (name === 'payment_step5_mode') updated.payment_step4_mode = val;
            if (name === 'payment_step4_transaction_id') updated.payment_step5_transaction_id = val;
            if (name === 'payment_step5_transaction_id') updated.payment_step4_transaction_id = val;
            const paymentFields = [
                'totalSaleAmount', 'deviceCharge', 'softwareCharge', 'technicianCharge',
                'simCharge', 'courierCharge', 'amountPaid'
            ];
            if (paymentFields.includes(name)) {
                Object.assign(updated, calculatePaymentTotals(updated));
            }
            return updated;
        });
        if (sameAsCustomerDetailsAddress && (name === 'location' || name === 'pincode')) {
            setDeliveryAddress((previous) => ({
                ...previous,
                [name === 'location' ? 'delivery_city' : 'delivery_pincode']: val
            }));
        }
        setError('');
    };

    const handleDeviceCountChange = (val) => {
        setDeviceCount(val);
        if (val === '') return;
        const count = parseInt(val, 10);
        if (isNaN(count) || count < 1) return;

        setDeviceRows((prev) => {
            if (prev.length === count) return prev;
            if (count < prev.length) {
                return prev.slice(0, count);
            } else {
                const newRows = [...prev];
                for (let i = prev.length; i < count; i++) {
                    newRows.push({
                        id: Date.now() + i,
                        device_model_id: '',
                        device_id: '',
                        vehicle_index: 0
                    });
                }
                return newRows;
            }
        });
    };

    const handleSimCountChange = (val) => {
        setSimCount(val);
        if (val === '') return;
        const count = parseInt(val, 10);
        if (isNaN(count) || count < 1) return;

        setSimRows((prev) => {
            if (prev.length === count) return prev;
            if (count < prev.length) {
                return prev.slice(0, count);
            } else {
                const newRows = [...prev];
                for (let i = prev.length; i < count; i++) {
                    newRows.push({
                        id: Date.now() + i,
                        sim_type: '',
                        sim_id: '',
                        voice_sim: false,
                        vehicle_index: 0
                    });
                }
                return newRows;
            }
        });
    };

    const handleRowDeviceModelChange = (index, modelId) => {
        setDeviceRows((prev) =>
            prev.map((row, idx) => idx === index ? { ...row, device_model_id: modelId, device_id: '' } : row)
        );
    };

    const handleRowDeviceIdChange = (index, devId) => {
        setDeviceRows((prev) =>
            prev.map((row, idx) => idx === index ? { ...row, device_id: devId } : row)
        );
    };

    const handleRowSimTypeChange = (index, typeVal) => {
        setSimRows((prev) =>
            prev.map((row, idx) => idx === index ? { ...row, sim_type: typeVal, sim_id: '' } : row)
        );
    };

    const handleRowSimIdChange = (index, sId) => {
        setSimRows((prev) =>
            prev.map((row, idx) => idx === index ? { ...row, sim_id: sId } : row)
        );
    };

    const handleRowVoiceSimChange = (index, checked) => {
        setSimRows((prev) =>
            prev.map((row, idx) => idx === index ? { ...row, voice_sim: checked } : row)
        );
    };

    // Load available stock and master data
    useEffect(() => {
        const fetchStockData = async () => {
            setLoadingStock(true);
            try {
                const res = await api.get('/courier/available_stock.php');
                if (res.data?.success) {
                    const data = res.data.data;
                    setDealersList(data.dealers || []);
                    setTechniciansList(data.technicians || []);
                    setDeviceModels(data.device_models || []);
                    setAllAvailableImeis(data.available_imeis || []);
                    setSimTypesList(data.sim_types || []);
                    setAllAvailableSims(data.available_sims || []);
                    setPlatformsList(data.platforms || []);
                    setVehicleTypesList(data.vehicle_types || []);
                    setValiditiesList(data.validities || []);
                    setSaleAmountsList(data.sale_amounts || []);
                }
            } catch (err) {
                console.error('Failed to fetch available stock for courier modal', err);
            } finally {
                setLoadingStock(false);
            }
            try {
                const response = await api.get('/users/list.php?scope=lead_closure_by_users');
                setClosureUsersList(response.data?.data?.users || []);
            } catch (err) {
                console.error('Failed to fetch Lead Closure By users for courier modal', err);
            }
        };

        if (isOpen) {
            fetchStockData();
        }
    }, [isOpen]);

    useEffect(() => () => {
        if (customerSearchTimeoutRef.current) clearTimeout(customerSearchTimeoutRef.current);
        customerSearchRequestRef.current += 1;
    }, []);

    useEffect(() => {
        const form = courierFormRef.current;
        if (!form || !isOpen) return undefined;

        const preventNumberWheel = (event) => {
            if (event.target?.type === 'number') {
                event.preventDefault();
            }
        };

        form.addEventListener('wheel', preventNumberWheel, { passive: false });
        return () => form.removeEventListener('wheel', preventNumberWheel);
    }, [isOpen, editData]);

    // Populate edit data
    useEffect(() => {
        if (editData && isOpen) {
            setSameAsCustomerDetailsAddress(false);
            const toPerson = editData.courier_to_person || 'Dealer';
            setCourierToPerson(toPerson);
            setSelectedDealer(editData.dealer_id ? String(editData.dealer_id) : '');
            setSelectedTechnician(editData.technician_id ? String(editData.technician_id) : '');
            let savedRequestData = {};
            try {
                savedRequestData = typeof editData.new_customer_data === 'string'
                    ? JSON.parse(editData.new_customer_data)
                    : (editData.new_customer_data || {});
            } catch (e) {
                console.error('Failed to parse saved courier workflow data', e);
            }
            const legacyTransactionEntries = savedRequestData.step4?.transactionId
                ? [{
                    transaction_type: 'new',
                    transaction_id: savedRequestData.step4.transactionId,
                    amount: savedRequestData.step5?.amountPaid || '',
                    payment_mode: savedRequestData.step4.paymentMode || '',
                    payment_date: savedRequestData.step5?.paymentDate || getTodayDate()
                }]
                : [];
            const savedVehicles = Array.isArray(savedRequestData.vehicles) && savedRequestData.vehicles.length
                ? savedRequestData.vehicles
                : (savedRequestData.step2 ? (() => {
                    const replacement = savedRequestData.replacement || {};
                    const replacementTotal = Number(replacement.replacement_total_amount || 0);
                    const replacementPaid = Number(replacement.replacement_amount_paid || 0);
                    const replacementPending = Number(
                        replacement.replacement_amount_pending
                        ?? Math.max(0, replacementTotal - replacementPaid)
                    );
                    const replacementStatus = replacement.replacement_payment_status
                        || (replacementTotal <= 0
                            ? 'Not Paid'
                            : replacementPaid >= replacementTotal
                                ? 'Paid'
                                : replacementPaid > 0
                                    ? 'Partially Paid'
                                    : 'Not Paid');
                    const replacementSubmitterId = replacement.submitted_by_user_id
                        || savedRequestData.step3?.lead_closure_by_user_id
                        || editData.requested_by_user_id
                        || null;
                    const fallbackInstallation = {
                        ...(savedRequestData.step3 || {}),
                        installation_person_type: 'Direct',
                        installation_person_id: null,
                        lead_closure_by_type: 'ET Office',
                        lead_closure_by_user_id: replacementSubmitterId,
                        lead_closure_by_name: replacement.submitted_by_name
                            || savedRequestData.replacement_display?.['Lead Closure By']
                            || editData.requested_by_name
                            || '',
                        installation_date: replacement.existing_installation_date
                            || editData.replacement_installation_date
                            || savedRequestData.step3?.installation_date
                            || getTodayDate()
                    };
                    return [{
                        ...savedRequestData.step2,
                        installation: savedRequestData.source === 'customer_vehicle_replacement'
                            ? fallbackInstallation
                            : savedRequestData.step3,
                        payment_part1: savedRequestData.step4 ? {
                            total_sale_amount: savedRequestData.step4.totalSaleAmount,
                            transaction_id: savedRequestData.step4.transactionId,
                            payment_mode: savedRequestData.step4.paymentMode
                        } : (savedRequestData.source === 'customer_vehicle_replacement' ? {
                            total_sale_amount: replacementTotal,
                            transaction_id: replacement.transaction_id || null,
                            payment_mode: replacement.payment_mode || null
                        } : null),
                        payment_part2: savedRequestData.step5 ? {
                            ...savedRequestData.step5,
                            transaction_entries: legacyTransactionEntries
                        } : (savedRequestData.source === 'customer_vehicle_replacement' ? {
                            total_sale_amount: replacementTotal,
                            device_charge: Number(replacement.replacement_device_charge || 0),
                            software_charge: 0,
                            technician_charge: 0,
                            sim_charge: Number(replacement.replacement_sim_charge || 0),
                            courier_charge: 0,
                            total_amount: replacementTotal,
                            amount_paid: replacementPaid,
                            amount_pending: replacementPending,
                            payment_status: replacementStatus,
                            payment_mode: replacement.payment_mode || null,
                            transaction_id: replacement.transaction_id || null,
                            transaction_entries: legacyTransactionEntries
                        } : null)
                    }];
                })() : []);
            const replacement = savedRequestData.replacement || {};
            const replacementTotal = Number(replacement.replacement_total_amount || 0);
            const replacementPaid = Number(replacement.replacement_amount_paid || 0);
            const replacementPending = Number(
                replacement.replacement_amount_pending
                ?? Math.max(0, replacementTotal - replacementPaid)
            );
            const replacementStatus = replacement.replacement_payment_status
                || (replacementTotal <= 0
                    ? 'Not Paid'
                    : replacementPaid >= replacementTotal
                        ? 'Paid'
                        : replacementPaid > 0
                            ? 'Partially Paid'
                            : 'Not Paid');
            const replacementDeviceCharge = Number(
                replacement.replacement_device_charge
                ?? (replacement.replacement_type === 'Device Change' ? replacementTotal : 0)
            );
            const replacementSimCharge = Number(
                replacement.replacement_sim_charge
                ?? (replacement.replacement_type === 'SIM Change' ? replacementTotal : 0)
            );
            const vehiclesToEdit = savedRequestData.source === 'customer_vehicle_replacement'
                ? savedVehicles.map((vehicle) => ({
                    ...vehicle,
                    installation: {
                        ...(vehicle.installation || {}),
                        installation_person_type: 'Direct',
                        installation_person_id: null,
                        lead_closure_by_type: 'ET Office',
                        lead_closure_by_user_id: replacement.submitted_by_user_id
                            || vehicle.installation?.lead_closure_by_user_id
                            || editData.requested_by_user_id
                            || null,
                        lead_closure_by_name: replacement.submitted_by_name
                            || vehicle.installation?.lead_closure_by_name
                            || savedRequestData.replacement_display?.['Lead Closure By']
                            || editData.requested_by_name
                            || '',
                        installation_date: replacement.existing_installation_date
                            || vehicle.installation?.installation_date
                            || editData.replacement_installation_date
                            || getTodayDate()
                    },
                    payment_part1: {
                        ...(vehicle.payment_part1 || {}),
                        total_sale_amount: replacementTotal,
                        payment_mode: replacement.payment_mode || '',
                        transaction_id: replacement.transaction_id || '',
                        payment_date: replacement.payment_date || ''
                    },
                    payment_part2: {
                        ...(vehicle.payment_part2 || {}),
                        total_sale_amount: replacementTotal,
                        device_charge: replacementDeviceCharge,
                        software_charge: 0,
                        technician_charge: 0,
                        sim_charge: replacementSimCharge,
                        courier_charge: 0,
                        total_amount: replacementTotal,
                        amount_paid: replacementPaid,
                        amount_pending: replacementPending,
                        payment_status: replacementStatus,
                        payment_mode: replacement.payment_mode || '',
                        transaction_id: replacement.transaction_id || '',
                        payment_date: replacement.payment_date || ''
                    }
                }))
                : savedVehicles;
            if (vehiclesToEdit.length) {
                setVehicleCount(Number(savedRequestData.vehicle_count || vehiclesToEdit.length));
                setVehicleForms(vehiclesToEdit.map(createCourierVehicleForm));
            } else {
                setVehicleCount(1);
                setVehicleForms([createCourierVehicleForm()]);
            }
            const savedPayment = savedRequestData.payment_workflow || savedRequestData;
            if (toPerson === 'Dealer' || toPerson === 'Technician') {
                const savedEntries = Array.isArray(savedPayment.step5?.transaction_entries)
                    ? savedPayment.step5.transaction_entries
                    : [];
                setPaymentTransactions(savedEntries.length
                    ? savedEntries.map((entry) => ({
                        ...createCourierTransactionEntry(),
                        ...entry,
                        request_key: entry.request_key || createCourierTransactionEntry().request_key,
                        payment_date: entry.payment_date || getTodayDate()
                    }))
                    : [createCourierTransactionEntry()]);
                setNewCustomerForm({
                    ...initialNewCustomerForm,
                    totalSaleAmount: savedPayment.step4?.totalSaleAmount || '',
                    payment_step4_transaction_id: savedPayment.step4?.transactionId || '',
                    payment_step4_mode: savedPayment.step4?.paymentMode || '',
                    deviceCharge: savedPayment.step5?.deviceCharge || '',
                    softwareCharge: savedPayment.step5?.softwareCharge || '',
                    technicianCharge: savedPayment.step5?.technicianCharge || '',
                    simCharge: savedPayment.step5?.simCharge || '',
                    courierCharge: savedPayment.step5?.courierCharge || '',
                    amountPaid: savedPayment.step5?.amountPaid || '0',
                    payment_step5_mode: savedPayment.step4?.paymentMode || savedPayment.step5?.paymentMode || '',
                    payment_step5_transaction_id: savedPayment.step4?.transactionId || savedPayment.step5?.transactionId || ''
                });
            }
            
            if (editData.is_new_customer) {
                setSelectedCustomer('__create_new__');
                try {
                    const parsed = typeof editData.new_customer_data === 'string' 
                        ? JSON.parse(editData.new_customer_data) 
                        : (editData.new_customer_data || {});
                    
                    setNewCustomerForm({
                        ...initialNewCustomerForm,
                        ...(parsed.step1 || {}),
                        activate_later: Boolean(parsed.activate_later),
                        ...(parsed.step2 ? {
                            vehicle_no: parsed.step2.vehicle_no || '',
                            vehicle_type_id: parsed.step2.vehicle_type_id || '',
                            vehicle_device_model_id: parsed.step2.device_model_id || '',
                            vehicle_imei_no: parsed.step2.imei_no || '',
                            vehicle_sim_no_1: parsed.step2.sim_no_1 || '',
                            vehicle_sim_no_2: parsed.step2.sim_no_2 || '',
                            validity_id: parsed.step2.validity_id || ''
                        } : {}),
                        ...(parsed.step3 ? {
                            installation_person_type: 'Direct',
                            installation_person_id: '',
                            installation_date: parsed.step3.installation_date || getTodayDate(),
                            lead_closure_by_user_id: parsed.step3.lead_closure_by_user_id || ''
                        } : {}),
                        ...(parsed.step4 ? {
                            totalSaleAmount: parsed.step4.totalSaleAmount || '',
                            payment_step4_transaction_id: parsed.step4.transactionId || '',
                            payment_step4_mode: parsed.step4.paymentMode || ''
                        } : {}),
                        ...(parsed.step5 ? {
                            deviceCharge: parsed.step5.deviceCharge || '',
                            softwareCharge: parsed.step5.softwareCharge || '',
                            technicianCharge: parsed.step5.technicianCharge || '',
                            simCharge: parsed.step5.simCharge || '',
                            courierCharge: parsed.step5.courierCharge || '',
                            totalAmount: parsed.step5.totalAmount || '',
                            cashToTechnician: Boolean(parsed.step5.cashToTechnician),
                            cashToDealer: Boolean(parsed.step5.cashToDealer),
                            amountPaid: parsed.step5.amountPaid || '0',
                            amountPending: parsed.step5.amountPending || '',
                            paymentStatus: parsed.step5.paymentStatus || 'Not Paid',
                            payment_step5_mode: parsed.step4?.paymentMode || parsed.step5.paymentMode || '',
                            payment_step5_transaction_id: parsed.step4?.transactionId || parsed.step5.transactionId || ''
                        } : {})
                    });
                } catch (e) {
                    console.error('Failed to parse new_customer_data', e);
                }
            } else if (toPerson === 'Customer') {
                setSelectedCustomer(editData.customer_id ? String(editData.customer_id) : '');
                if (editData.customer_id) {
                    api.get(`/courier/customer_lookup.php?customer_id=${encodeURIComponent(editData.customer_id)}`)
                        .then((response) => {
                            if (response.data?.success) {
                                const details = response.data?.data || {};
                                const customer = details.customer || null;
                                if (customer) {
                                    setCustomersList([customer]);
                                    setNewCustomerForm((previous) => ({
                                        ...previous,
                                        platform_id: customer.platform_id ? String(customer.platform_id) : '',
                                        username: customer.username || '',
                                        primary_mobile_no: customer.mobile_no || '',
                                        secondary_mobile_no: customer.secondary_mobile_no || '',
                                        email: customer.email || '',
                                        location: customer.location || '',
                                        pincode: customer.pincode || ''
                                    }));
                                }
                                setExistingCustomerVehicles(Array.isArray(details.vehicles) ? details.vehicles : []);
                            }
                        })
                        .catch((requestError) => {
                            console.error('Failed to load customer vehicles for courier edit', requestError);
                        });
                }
                try {
                    const parsed = typeof editData.new_customer_data === 'string'
                        ? JSON.parse(editData.new_customer_data)
                        : (editData.new_customer_data || {});
                    const savedInstallation = parsed.step3 || parsed.replacement || {};
                    setNewCustomerForm({
                        ...initialNewCustomerForm,
                        ...(parsed.step1 ? {
                            platform_id: parsed.step1.platform_id ? String(parsed.step1.platform_id) : '',
                            username: parsed.step1.username || '',
                            primary_mobile_no: parsed.step1.primary_mobile_no || '',
                            secondary_mobile_no: parsed.step1.secondary_mobile_no || '',
                            email: parsed.step1.email || '',
                            location: parsed.step1.location || '',
                            pincode: parsed.step1.pincode || ''
                        } : {}),
                        ...(parsed.step2 ? {
                            vehicle_no: parsed.step2.vehicle_no || '',
                            vehicle_type_id: parsed.step2.vehicle_type_id || '',
                            vehicle_device_model_id: parsed.step2.device_model_id || '',
                            vehicle_imei_no: parsed.step2.imei_no || '',
                            vehicle_sim_no_1: parsed.step2.sim_no_1 || '',
                            vehicle_sim_no_2: parsed.step2.sim_no_2 || '',
                            validity_id: parsed.step2.validity_id || ''
                        } : {}),
                        ...(savedInstallation ? {
                            installation_person_type: savedInstallation.installation_person_type || 'Direct',
                            installation_person_id: savedInstallation.installation_person_id || '',
                            installation_date: savedInstallation.installation_date || getTodayDate(),
                            lead_closure_by_user_id: savedInstallation.lead_closure_by_user_id || ''
                        } : {}),
                        ...(parsed.step4 ? {
                            totalSaleAmount: parsed.step4.totalSaleAmount || '',
                            payment_step4_transaction_id: parsed.step4.transactionId || '',
                            payment_step4_mode: parsed.step4.paymentMode || ''
                        } : {}),
                        ...(parsed.step5 ? {
                            deviceCharge: parsed.step5.deviceCharge || '',
                            softwareCharge: parsed.step5.softwareCharge || '',
                            technicianCharge: parsed.step5.technicianCharge || '',
                            simCharge: parsed.step5.simCharge || '',
                            courierCharge: parsed.step5.courierCharge || '',
                            totalAmount: parsed.step5.totalAmount || '',
                            amountPaid: parsed.step5.amountPaid || '0',
                            amountPending: parsed.step5.amountPending || '',
                            paymentStatus: parsed.step5.paymentStatus || 'Not Paid',
                            payment_step5_mode: parsed.step4?.paymentMode || parsed.step5.paymentMode || '',
                            payment_step5_transaction_id: parsed.step4?.transactionId || parsed.step5.transactionId || ''
                        } : {})
                    });
                } catch (e) {
                    console.error('Failed to parse existing customer workflow data', e);
                }
            }

            setAssetType(editData.asset_type || 'device');
            setDeviceCount(editData.device_count ? Number(editData.device_count) : 1);
            setSimCount(editData.sim_count ? Number(editData.sim_count) : 1);

            setDeviceRows([
                {
                    id: 1,
                    device_model_id: editData.device_model_id ? String(editData.device_model_id) : '',
                    device_id: editData.device_id ? String(editData.device_id) : '',
                    vehicle_index: Number(editData.device_vehicle_index || 0)
                }
            ]);
            setSimRows([
                {
                    id: 1,
                    sim_type: editData.sim_type || '',
                    sim_id: editData.sim_id ? String(editData.sim_id) : '',
                    voice_sim: false,
                    vehicle_index: Number(editData.sim_vehicle_index || 0)
                }
            ]);

            setSoftware(editData.software || '');
            setCourierDate(editData.courier_date || getTodayDate());
            setNotes(editData.notes || '');
            setDeliveryAddress({
                ...initialDeliveryAddress,
                delivery_recipient_name: editData.delivery_recipient_name || '',
                delivery_mobile_no: editData.delivery_mobile_no || '',
                delivery_address_line1: editData.delivery_address_line1 || '',
                delivery_address_line2: editData.delivery_address_line2 || '',
                delivery_city: editData.delivery_city || '',
                delivery_district: editData.delivery_district || '',
                delivery_state: editData.delivery_state || DEFAULT_DELIVERY_STATE,
                delivery_pincode: editData.delivery_pincode || '',
                delivery_notes: editData.delivery_notes || ''
            });
            setPaymentDetails({
                ...initialCourierPayment,
                payment_amount: editData.payment_amount ?? '',
                payment_status: editData.payment_status || 'Pending',
                payment_method: editData.payment_method || '',
                payment_transaction_id: editData.payment_transaction_id || '',
                payment_date: editData.payment_date || '',
                payment_notes: editData.payment_notes || ''
            });
            setError('');
        } else if (!editData && isOpen) {
            const savedDraft = readCourierCreateDraft();
            setCourierToPerson(isEmployeeRole && !editData
                ? 'Customer'
                : savedDraft?.courierToPerson || 'Dealer');
            setSelectedDealer(savedDraft?.selectedDealer || '');
            setSelectedTechnician(savedDraft?.selectedTechnician || '');
            setSelectedCustomer(savedDraft?.selectedCustomer || '');
            setNewCustomerForm({
                ...initialNewCustomerForm,
                ...(savedDraft?.newCustomerForm || {}),
                lead_closure_by_user_id: isEmployeeRole
                    ? String(currentUserId || '')
                    : (savedDraft?.newCustomerForm?.lead_closure_by_user_id || '')
            });
            setVehicleCount(savedDraft?.vehicleCount || 1);
            setVehicleForms(
                Array.isArray(savedDraft?.vehicleForms) && savedDraft.vehicleForms.length
                    ? savedDraft.vehicleForms
                    : [createCourierVehicleForm()]
            );
            setExistingCustomerVehicles(
                Array.isArray(savedDraft?.existingCustomerVehicles)
                    ? savedDraft.existingCustomerVehicles
                    : []
            );
            setSameAsCustomerDetailsAddress(Boolean(savedDraft?.sameAsCustomerDetailsAddress));
            setAssetType(savedDraft?.assetType || 'device');
            setDeviceCount(savedDraft?.deviceCount || 1);
            setSimCount(savedDraft?.simCount || 1);
            setDeviceRows(
                Array.isArray(savedDraft?.deviceRows) && savedDraft.deviceRows.length
                    ? savedDraft.deviceRows
                    : [{ id: 1, device_model_id: '', device_id: '', vehicle_index: 0 }]
            );
            setSimRows(
                Array.isArray(savedDraft?.simRows) && savedDraft.simRows.length
                    ? savedDraft.simRows
                    : [{ id: 1, sim_type: '', sim_id: '', voice_sim: false, vehicle_index: 0 }]
            );
            setSoftware(savedDraft?.software || '');
            setCourierDate(savedDraft?.courierDate || getTodayDate());
            setNotes(savedDraft?.notes || '');
            setDeliveryAddress({
                ...initialDeliveryAddress,
                ...(savedDraft?.deliveryAddress || {}),
                delivery_state: savedDraft?.deliveryAddress?.delivery_state || DEFAULT_DELIVERY_STATE
            });
            setPaymentDetails({
                ...initialCourierPayment,
                ...(savedDraft?.paymentDetails || {})
            });
            setPaymentTransactions(
                Array.isArray(savedDraft?.paymentTransactions) && savedDraft.paymentTransactions.length
                    ? savedDraft.paymentTransactions
                    : [createCourierTransactionEntry()]
            );
            setError('');
            setDraftHydrated(true);
        }
    }, [editData, isOpen]);

    useEffect(() => {
        if (!draftHydrated || editData || !isOpen) return;

        try {
            sessionStorage.setItem(COURIER_CREATE_DRAFT_KEY, JSON.stringify({
                courierToPerson,
                selectedDealer,
                selectedTechnician,
                selectedCustomer,
                newCustomerForm,
                vehicleCount,
                vehicleForms,
                existingCustomerVehicles,
                sameAsCustomerDetailsAddress,
                assetType,
                deviceCount,
                simCount,
                deviceRows,
                simRows,
                software,
                courierDate,
                notes,
                deliveryAddress,
                paymentDetails,
                paymentTransactions
            }));
        } catch (saveError) {
            console.error('Failed to save courier create draft', saveError);
        }
    }, [
        draftHydrated,
        editData,
        isOpen,
        courierToPerson,
        selectedDealer,
        selectedTechnician,
        selectedCustomer,
        newCustomerForm,
        vehicleCount,
        vehicleForms,
        existingCustomerVehicles,
        sameAsCustomerDetailsAddress,
        assetType,
        deviceCount,
        simCount,
        deviceRows,
        simRows,
        software,
        courierDate,
        notes,
        deliveryAddress,
        paymentDetails,
        paymentTransactions
    ]);

    // Options mapping
    const dealerOptions = dealersList.map((d) => ({
        value: String(d.id),
        label: `${d.dealer_name}${d.installation_status ? ` - ${d.installation_status}` : ''}`
    }));

    const technicianOptions = techniciansList.map((t) => ({
        value: String(t.id),
        label: `${t.technician_name}${t.location ? ` (${t.location})` : ''}`
    }));

    const customerOptions = [
        { value: '__create_new__', label: '+ Create New Customer' },
        ...customersList.map((c) => ({
            value: String(c.id),
            label: `${c.username}${c.mobile_no ? ` - ${c.mobile_no}` : ''}${c.status ? ` - ${c.status}` : ''}`
        }))
    ];

    const handleCustomerSearch = (search) => {
        if (customerSearchTimeoutRef.current) clearTimeout(customerSearchTimeoutRef.current);
        const requestId = ++customerSearchRequestRef.current;
        const trimmedSearch = search.trim();
        if (!trimmedSearch) {
            setCustomerLookupLoading(false);
            setCustomersList([]);
            return;
        }
        if (/^\d+$/.test(trimmedSearch) && trimmedSearch.length !== 10) {
            setCustomerLookupLoading(false);
            setCustomersList([]);
            return;
        }

        setCustomerLookupLoading(true);
        customerSearchTimeoutRef.current = setTimeout(async () => {
            try {
                const response = await api.get('/courier/customer_lookup.php', {
                    params: { search: trimmedSearch }
                });
                if (requestId === customerSearchRequestRef.current) {
                    setCustomersList(response.data?.data?.customers || []);
                }
            } catch (lookupError) {
                if (requestId === customerSearchRequestRef.current) {
                    setCustomersList([]);
                    triggerError(lookupError.response?.data?.message || 'Unable to search customers.');
                }
            } finally {
                if (requestId === customerSearchRequestRef.current) {
                    setCustomerLookupLoading(false);
                }
            }
        }, 250);
    };

    // Auto-select software when dealer is chosen
    const currentDealer = dealersList.find(d => String(d.id) === String(selectedDealer));
    const assignedSoftware = getDealerAssignedSoftware(currentDealer);
    const availableSoftwareOptions = (courierToPerson === 'Dealer' && currentDealer && assignedSoftware.length > 0)
        ? assignedSoftware.map(s => ({ value: s, label: s }))
        : softwareDropdownOptions;

    useEffect(() => {
        if (courierToPerson === 'Dealer' && currentDealer && assignedSoftware.length > 0) {
            if (!software || !assignedSoftware.includes(software)) {
                setSoftware(assignedSoftware[0]);
            }
        }
    }, [selectedDealer, courierToPerson]);

    const isApproved = isEdit && editData?.approval_status === 'Approved';
    const isVerificationLinked = Boolean(editData?.requires_customer_verification);
    const isSupportedPerson = true;

    const handleSubmit = async (e) => {
        e.preventDefault();

        if (courierToPerson === 'Dealer' && !selectedDealer) {
            triggerError("Please select a Dealer.");
            return;
        }

        if (courierToPerson === 'Technician' && !selectedTechnician) {
            triggerError("Please select a Technician.");
            return;
        }

        if (courierToPerson === 'Customer' && !selectedCustomer) {
            triggerError("Please select a Customer or choose '+ Create New Customer'.");
            return;
        }

        if (showCustomerWorkflowSections) {
            if (!software || !getSoftwarePlatformId()) {
                triggerError('Select a Software that exactly matches an active Customer Platform.');
                return;
            }
            if (!getSelectedPlatformId()) {
                triggerError(isCreatingNewCustomer
                    ? 'Select a Platform for the new customer.'
                    : 'The selected customer does not have a valid Platform.');
                return;
            }
            if (Number(getSelectedPlatformId()) !== Number(getSoftwarePlatformId())) {
                triggerError(isCreatingNewCustomer
                    ? 'Selected Platform must match the Software selected below.'
                    : 'Selected Software must match the selected customer’s active Platform.');
                return;
            }
        }

        if (isCreatingNewCustomer) {
            if (!newCustomerForm.username.trim() && (!newCustomerForm.activate_later || activateLaterEdit)) {
                triggerError("Username is required for New Customer.");
                return;
            }
            if (newCustomerForm.username.trim() && !/^[a-zA-Z0-9.@_-]+$/.test(newCustomerForm.username.trim())) {
                triggerError("Username can contain only letters, numbers, @, dot, underscore and hyphen.");
                return;
            }
            if (!newCustomerForm.primary_mobile_no.trim()) {
                triggerError("Primary Mobile No is required for New Customer.");
                return;
            }
            if (!/^\d{10}$/.test(newCustomerForm.primary_mobile_no.trim())) {
                triggerError("Primary Mobile No must contain exactly 10 digits.");
                return;
            }
            if (newCustomerForm.secondary_mobile_no && !/^\d{10}$/.test(newCustomerForm.secondary_mobile_no.trim())) {
                triggerError("Secondary Mobile No must contain exactly 10 digits.");
                return;
            }
            if (newCustomerForm.secondary_mobile_no && newCustomerForm.secondary_mobile_no.trim() === newCustomerForm.primary_mobile_no.trim()) {
                triggerError("Secondary Mobile No cannot be the same as Primary Mobile No.");
                return;
            }
            if (!newCustomerForm.location.trim()) {
                triggerError("Location is required for New Customer.");
                return;
            }
            if (!/^\d{6}$/.test(newCustomerForm.pincode.trim())) {
                triggerError("Pincode must contain exactly 6 digits.");
                return;
            }
        }
        if (isExistingCustomer && newCustomerForm.installation_person_type !== 'Direct' && !newCustomerForm.installation_person_id) {
            triggerError('Select an Installation Person for the chosen Installation Type.');
            return;
        }

        if (showCustomerWorkflowSections) {
            if (!/^[1-9]\d*$/.test(String(vehicleCount)) || !Number.isSafeInteger(Number(vehicleCount)) ||
                vehicleForms.length !== Number(vehicleCount)) {
                triggerError('Total Vehicle Count must be a positive integer.');
                return;
            }
            for (let index = 0; index < vehicleForms.length; index += 1) {
                const vehicle = vehicleForms[index];
                const deviceModel = deviceModels.find(
                    (item) => String(item.id) === String(vehicle.device_model_id)
                );
                const simRequired = !isCourierAis140DeviceModel(deviceModel?.name);
                if (!vehicle.vehicle_no.trim() || !vehicle.vehicle_type_id || !vehicle.device_model_id ||
                    (!isEmployeeRole && !/^\d{15}$/.test(vehicle.imei_no)) ||
                    (!isEmployeeRole && simRequired && !vehicle.sim_no_1) ||
                    !vehicle.validity_id) {
                    triggerError(`Complete the required vehicle details for Vehicle ${index + 1}.`);
                    return;
                }
                if (!vehicle.installation_date ||
                    (vehicle.installation_person_type !== 'Direct' && !vehicle.installation_person_id)) {
                    triggerError(`Complete the installation details for Vehicle ${index + 1}.`);
                    return;
                }

                if (!isReplacementCourierEdit) {
                    const saleCents = currencyToCents(vehicle.totalSaleAmount);
                    const chargeCents = [
                        vehicle.deviceCharge,
                        vehicle.softwareCharge,
                        vehicle.technicianCharge,
                        vehicle.simCharge,
                        vehicle.courierCharge
                    ].map(currencyToCents);
                    if (saleCents === null || saleCents <= 0 || chargeCents.some((amount) => amount === null || amount < 0)) {
                        triggerError(`Enter valid non-negative payment amounts for Vehicle ${index + 1}.`);
                        return;
                    }
                    const payableCents = chargeCents.reduce((total, amount) => total + amount, 0) || saleCents;
                    const enteredTransactions = vehicle.transaction_entries.filter((entry) => (
                        String(entry.amount || '').trim() !== '' ||
                        String(entry.transaction_id || '').trim() !== '' ||
                        String(entry.payment_mode || '').trim() !== ''
                    ));
                    const allocationsCents = enteredTransactions.reduce((total, entry) => {
                        const amount = currencyToCents(entry.amount);
                        return amount === null ? null : total + amount;
                    }, 0);
                    if (allocationsCents === null || allocationsCents < 0 || allocationsCents > payableCents) {
                        triggerError(`Transaction allocations cannot exceed the payable amount for Vehicle ${index + 1}.`);
                        return;
                    }
                    const amountPaidCents = currencyToCents(vehicle.amountPaid);
                    if (amountPaidCents === null || amountPaidCents < 0 || amountPaidCents !== allocationsCents) {
                        triggerError(`Amount Paid must match the transaction allocations for Vehicle ${index + 1}.`);
                        return;
                    }
                    for (let entryIndex = 0; entryIndex < vehicle.transaction_entries.length; entryIndex += 1) {
                        const entry = vehicle.transaction_entries[entryIndex];
                        if (!String(entry.amount || '').trim() &&
                            !String(entry.transaction_id || '').trim() &&
                            !String(entry.payment_mode || '').trim()) continue;
                        const amountCents = currencyToCents(entry.amount);
                        if (amountCents === null || amountCents <= 0 || !entry.payment_mode) {
                            triggerError(`Enter a valid amount and payment mode for Vehicle ${index + 1}, transaction ${entryIndex + 1}.`);
                            return;
                        }
                        if (entry.transaction_type === 'none') {
                            if (entry.payment_mode !== 'Cash' || entry.transaction_id) {
                                triggerError(`Cash / No Transaction ID can only use Cash mode for Vehicle ${index + 1}.`);
                                return;
                            }
                        } else if (!/^\d{6}$/.test(entry.transaction_id)) {
                            triggerError(`Transaction ID must contain exactly 6 digits for Vehicle ${index + 1}, transaction ${entryIndex + 1}.`);
                            return;
                        } else if (entry.payment_mode === 'Cash') {
                            triggerError('Cash payments must use the Cash / No Transaction ID option.');
                            return;
                        }
                        if (entry.transaction_type === 'new') {
                            const originalAmountCents = currencyToCents(entry.original_transaction_amount);
                            if (originalAmountCents === null || originalAmountCents < amountCents) {
                                triggerError(`Original transaction amount must cover the allocation for Vehicle ${index + 1}, transaction ${entryIndex + 1}.`);
                                return;
                            }
                        }
                        if (entry.transaction_type === 'existing' &&
                            (!entry.lookup || amountCents > currencyToCents(entry.lookup.available_balance))) {
                            triggerError(`Existing transaction ${entry.transaction_id} has insufficient or unverified balance.`);
                            return;
                        }
                    }
                }
            }
            if (!isReplacementCourierEdit && paymentMismatchError) {
                triggerError(paymentMismatchError);
                return;
            }
            if ((assetType === 'device' || assetType === 'both') &&
                deviceRows.some((row) => !Number.isInteger(Number(row.vehicle_index)) ||
                    Number(row.vehicle_index) < 0 || Number(row.vehicle_index) >= Number(vehicleCount))) {
                triggerError('Assign every selected device to a vehicle.');
                return;
            }
            if ((assetType === 'sim' || assetType === 'both') &&
                simRows.some((row) => !Number.isInteger(Number(row.vehicle_index)) ||
                    Number(row.vehicle_index) < 0 || Number(row.vehicle_index) >= Number(vehicleCount))) {
                triggerError('Assign every selected SIM to a vehicle.');
                return;
            }
        }

        const saleAmountCents = currencyToCents(newCustomerForm.totalSaleAmount);
        const amountPaidCents = currencyToCents(newCustomerForm.amountPaid);
        const chargeValuesCents = [
            newCustomerForm.deviceCharge,
            newCustomerForm.softwareCharge,
            newCustomerForm.technicianCharge,
            newCustomerForm.simCharge,
            newCustomerForm.courierCharge
        ].map(currencyToCents);
        const saleAmount = Number(newCustomerForm.totalSaleAmount) || 0;
        const paymentMode = newCustomerForm.payment_step4_mode;
        const transactionId = newCustomerForm.payment_step4_transaction_id.trim();
        const chargeValues = [
            Number(newCustomerForm.deviceCharge) || 0,
            Number(newCustomerForm.softwareCharge) || 0,
            Number(newCustomerForm.technicianCharge) || 0,
            Number(newCustomerForm.simCharge) || 0,
            Number(newCustomerForm.courierCharge) || 0
        ];
        const totalChargesCents = chargeValuesCents.reduce((total, charge) => total + (charge || 0), 0);
        const totalCharges = totalChargesCents / 100;
        const amountPaid = Number(newCustomerForm.amountPaid) || 0;
        const hasPaymentData = saleAmount > 0 || paymentMode || transactionId ||
            totalCharges > 0 || amountPaid > 0;
        if (!showCustomerWorkflowSections && hasPaymentData) {
            const enteredTransactions = paymentTransactions.filter((entry) => (
                String(entry.amount || '').trim() !== '' ||
                String(entry.transaction_id || '').trim() !== '' ||
                String(entry.payment_mode || '').trim() !== ''
            ));
            const transactionTotalCents = enteredTransactions.reduce((total, entry) => {
                const amount = currencyToCents(entry.amount);
                return amount === null ? null : total + amount;
            }, 0);
            if (transactionTotalCents === null || transactionTotalCents < 0
                || transactionTotalCents !== amountPaidCents) {
                triggerError('Amount Paid must match the transaction allocations.');
                return;
            }
            for (let entryIndex = 0; entryIndex < paymentTransactions.length; entryIndex += 1) {
                const entry = paymentTransactions[entryIndex];
                if (!String(entry.amount || '').trim()
                    && !String(entry.transaction_id || '').trim()
                    && !String(entry.payment_mode || '').trim()) continue;
                const amountCents = currencyToCents(entry.amount);
                if (amountCents === null || amountCents <= 0 || !entry.payment_mode) {
                    triggerError(`Enter a valid amount and payment mode for transaction ${entryIndex + 1}.`);
                    return;
                }
                if (entry.transaction_type === 'none') {
                    if (entry.payment_mode !== 'Cash' || entry.transaction_id) {
                        triggerError('Cash / No Transaction ID can only use Cash mode without a transaction ID.');
                        return;
                    }
                } else if (!/^\d{6}$/.test(entry.transaction_id)) {
                    triggerError(`Transaction ID must contain exactly 6 digits for transaction ${entryIndex + 1}.`);
                    return;
                }
                if (entry.transaction_type === 'new') {
                    const originalAmountCents = currencyToCents(entry.original_transaction_amount);
                    if (originalAmountCents === null || originalAmountCents < amountCents) {
                        triggerError(`Original transaction amount must cover transaction ${entryIndex + 1}.`);
                        return;
                    }
                }
                if (entry.transaction_type === 'existing'
                    && (!entry.lookup || amountCents > currencyToCents(entry.lookup.available_balance))) {
                    triggerError(`Existing transaction ${entry.transaction_id} has insufficient or unverified balance.`);
                    return;
                }
            }
        }
        if (!showCustomerWorkflowSections &&
            (saleAmountCents === null || amountPaidCents === null || chargeValuesCents.some((amount) => amount === null))) {
            triggerError('Payment amounts and charges must be valid currency amounts.');
            return;
        }
        if (!showCustomerWorkflowSections &&
            (saleAmount < 0 || chargeValues.some((charge) => charge < 0) || amountPaid < 0)) {
            triggerError('Payment amounts and charges cannot be negative.');
            return;
        }
        if (!showCustomerWorkflowSections && paymentMismatchError) {
            triggerError(paymentMismatchError);
            return;
        }
        if (!showCustomerWorkflowSections && hasPaymentData && saleAmount <= 0) {
            triggerError('Total Sale Amount is required when entering payment details.');
            return;
        }
        if (!showCustomerWorkflowSections && chargeValuesCents.some((charge) => charge > saleAmountCents)) {
            triggerError('An individual charge cannot exceed Total Sale Amount.');
            return;
        }
        if (!showCustomerWorkflowSections &&
            amountPaidCents > (totalChargesCents > 0 ? totalChargesCents : saleAmountCents)) {
            triggerError('Amount Paid cannot exceed Total Amount.');
            return;
        }
        if (!showCustomerWorkflowSections && transactionId && !/^\d{6}$/.test(transactionId)) {
            triggerError('Transaction ID must contain exactly 6 digits.');
            return;
        }
        if (!showCustomerWorkflowSections && transactionId && !paymentMode) {
            triggerError('Payment Mode is required when Transaction ID is entered.');
            return;
        }
        if (!showCustomerWorkflowSections && paymentMode && paymentMode !== 'Cash' && !transactionId) {
            triggerError('Transaction ID is required for the selected Payment Mode.');
            return;
        }

        const numDeviceCount = parseInt(deviceCount, 10);
        if ((assetType === 'device' || assetType === 'both') && (isNaN(numDeviceCount) || numDeviceCount < 1)) {
            triggerError("Device Count must be a positive integer (minimum 1).");
            return;
        }

        const numSimCount = parseInt(simCount, 10);
        if ((assetType === 'sim' || assetType === 'both') && (isNaN(numSimCount) || numSimCount < 1)) {
            triggerError("SIM Count must be a positive integer (minimum 1).");
            return;
        }

        if ((assetType === 'device' || assetType === 'both')) {
            for (let i = 0; i < deviceRows.length; i++) {
                if (!deviceRows[i].device_model_id || (!isEmployeeRole && !deviceRows[i].device_id)) {
                    triggerError(`Please select Device Model and matching IMEI for Device ${i + 1}.`);
                    return;
                }
            }
        }

        if ((assetType === 'sim' || assetType === 'both')) {
            for (let i = 0; i < simRows.length; i++) {
                if (!simRows[i].sim_type || (!isEmployeeRole && !simRows[i].sim_id)) {
                    triggerError(`Please select SIM Type and matching SIM No for SIM ${i + 1}.`);
                    return;
                }
            }
        }

        const addressPayload = {
            ...deliveryAddress,
            delivery_recipient_name: deliveryAddress.delivery_recipient_name || (isCreatingNewCustomer ? newCustomerForm.username.trim() : ''),
            delivery_mobile_no: deliveryAddress.delivery_mobile_no || (isCreatingNewCustomer ? newCustomerForm.primary_mobile_no.trim() : '')
        };
        if (!addressPayload.delivery_recipient_name.trim()) {
            triggerError('Recipient Name is required for delivery.');
            return;
        }
        const mobileDigits = addressPayload.delivery_mobile_no.replace(/\D/g, '');
        if (!/^\+?[\d\s()-]+$/.test(addressPayload.delivery_mobile_no) || mobileDigits.length < 8 || mobileDigits.length > 15) {
            triggerError('Mobile Number must contain 8 to 15 digits.');
            return;
        }
        if (!addressPayload.delivery_address_line1.trim()) {
            triggerError('Address Line 1 is required for delivery.');
            return;
        }
        if (!addressPayload.delivery_city.trim()) {
            triggerError('City is required for delivery.');
            return;
        }
        if (!addressPayload.delivery_state.trim()) {
            triggerError('State is required for delivery.');
            return;
        }
        if (!/^\d{6}$/.test(addressPayload.delivery_pincode.trim())) {
            triggerError('PIN Code must contain exactly 6 digits.');
            return;
        }

        if (!courierDate) {
            triggerError("Please select Courier Date.");
            return;
        }

        setSaving(true);
        setError('');

        try {
            const devicesPayload = (assetType === 'device' || assetType === 'both')
                ? deviceRows.map(r => ({
                    device_model_id: Number(r.device_model_id),
                    device_id: isEmployeeRole ? 0 : Number(r.device_id),
                    vehicle_index: Number(r.vehicle_index)
                }))
                : [];

            const simsPayload = (assetType === 'sim' || assetType === 'both')
                ? simRows.map(r => ({
                    sim_type: r.sim_type,
                    sim_id: isEmployeeRole ? 0 : Number(r.sim_id),
                    voice_sim: Boolean(r.voice_sim),
                    vehicle_index: Number(r.vehicle_index)
                }))
                : [];

            const normalizedPaymentTransactions = paymentTransactions
                .filter((entry) => (
                    String(entry.amount || '').trim() !== '' ||
                    String(entry.transaction_id || '').trim() !== '' ||
                    String(entry.payment_mode || '').trim() !== ''
                ))
                .map((entry) => ({
                    request_key: entry.request_key,
                    transaction_type: entry.transaction_type,
                    transaction_id: entry.transaction_type === 'none' ? null : entry.transaction_id,
                    original_transaction_amount: entry.transaction_type === 'none'
                        ? null
                        : entry.transaction_type === 'new'
                            ? Number(entry.original_transaction_amount || entry.amount)
                            : Number(entry.lookup?.original_amount),
                    allocation_amount: Number(entry.amount),
                    amount: Number(entry.amount),
                    payment_mode: entry.payment_mode,
                    payment_date: entry.payment_date
                }));
            const firstPaymentTransaction = normalizedPaymentTransactions[0] || {};
            const paymentWorkflowData = {
                step4: {
                    totalSaleAmount: newCustomerForm.totalSaleAmount,
                    transactionId: firstPaymentTransaction.transaction_id || transactionId,
                    paymentMode: firstPaymentTransaction.payment_mode || paymentMode
                },
                step5: {
                    deviceCharge: newCustomerForm.deviceCharge,
                    softwareCharge: newCustomerForm.softwareCharge,
                    technicianCharge: newCustomerForm.technicianCharge,
                    simCharge: newCustomerForm.simCharge,
                    courierCharge: newCustomerForm.courierCharge,
                    totalAmount: calculatePaymentTotals(newCustomerForm).totalAmount,
                    amountPaid: String(amountPaid),
                    amountPending: calculatePaymentTotals(newCustomerForm).amountPending,
                    paymentStatus: calculatePaymentTotals(newCustomerForm).paymentStatus,
                    paymentMode: firstPaymentTransaction.payment_mode || paymentMode,
                    transactionId: firstPaymentTransaction.transaction_id || transactionId,
                    cashToTechnician: Boolean(newCustomerForm.cashToTechnician),
                    cashToDealer: Boolean(newCustomerForm.cashToDealer),
                    cashToEt: Boolean(newCustomerForm.cashToEt),
                    transaction_entries: normalizedPaymentTransactions
                }
            };
            const vehicleWorkflowData = vehicleForms.map((vehicle) => {
                const totals = getCourierVehiclePaymentTotals(vehicle);
                const transactionEntries = vehicle.transaction_entries.filter((entry) => (
                    String(entry.amount || '').trim() !== '' ||
                    String(entry.transaction_id || '').trim() !== '' ||
                    String(entry.payment_mode || '').trim() !== ''
                )).map((entry) => ({
                    request_key: entry.request_key,
                    transaction_type: entry.transaction_type,
                    transaction_id: entry.transaction_type === 'none' ? null : entry.transaction_id,
                    original_transaction_amount: entry.transaction_type === 'none'
                        ? null
                        : entry.transaction_type === 'new'
                            ? Number(entry.original_transaction_amount || entry.amount)
                            : Number(entry.lookup?.original_amount),
                    allocation_amount: Number(entry.amount),
                    amount: Number(entry.amount),
                    payment_mode: entry.payment_mode,
                    payment_date: entry.payment_date
                }));
                const firstTransaction = transactionEntries[0] || {};
                return {
                    vehicle_record_id: vehicle.vehicle_record_id,
                    vehicle_no: vehicle.vehicle_no.trim(),
                    vehicle_type_id: Number(vehicle.vehicle_type_id),
                    device_model_id: Number(vehicle.device_model_id),
                    imei_no: isEmployeeRole ? '' : vehicle.imei_no,
                    sim_no_1: isEmployeeRole ? '' : vehicle.sim_no_1,
                    sim_no_2: isEmployeeRole ? '' : (vehicle.sim_no_2 || ''),
                    validity_id: Number(vehicle.validity_id),
                    changed: { vehicle: true, installation: true, paymentPart1: true, paymentPart2: true },
                    installation: {
                        installation_person_type: isCreatingNewCustomer ? 'Direct' : vehicle.installation_person_type,
                        installation_person_id: isCreatingNewCustomer || !vehicle.installation_person_id
                            ? null
                            : Number(vehicle.installation_person_id),
                        installation_date: vehicle.installation_date,
                        lead_closure_by_user_id: isEmployeeRole
                            ? currentUserId || null
                            : vehicle.lead_closure_by_user_id
                                ? Number(vehicle.lead_closure_by_user_id)
                                : null
                    },
                    payment_part1: {
                        total_sale_amount: Number(vehicle.totalSaleAmount),
                        transaction_id: firstTransaction.transaction_id || null,
                        payment_mode: firstTransaction.payment_mode || null,
                        transaction_type: firstTransaction.transaction_type === 'none'
                            ? ''
                            : firstTransaction.transaction_type || '',
                        original_transaction_amount: firstTransaction.original_transaction_amount ?? null,
                        allocation_amount: firstTransaction.allocation_amount ?? null
                    },
                    payment_part2: {
                        total_sale_amount: Number(vehicle.totalSaleAmount),
                        transaction_id: firstTransaction.transaction_id || null,
                        payment_mode: firstTransaction.payment_mode || null,
                        device_charge: Number(vehicle.deviceCharge) || 0,
                        software_charge: Number(vehicle.softwareCharge) || 0,
                        technician_charge: Number(vehicle.technicianCharge) || 0,
                        sim_charge: Number(vehicle.simCharge) || 0,
                        courier_charge: Number(vehicle.courierCharge) || 0,
                        total_amount: totals.totalAmount,
                        amount_paid: totals.amountPaid,
                        amount_pending: totals.amountPending,
                        payment_status: totals.paymentStatus,
                        transaction_entries: transactionEntries
                    }
                };
            });
            const customerWorkflowData = showCustomerWorkflowSections ? {
                step1: {
                    platform_id: getSelectedPlatformId() || null,
                    username: isCreatingNewCustomer ? newCustomerForm.username.trim() : selectedCustomerDetails?.username || '',
                    primary_mobile_no: isCreatingNewCustomer ? newCustomerForm.primary_mobile_no.trim() : selectedCustomerDetails?.mobile_no || '',
                    secondary_mobile_no: isCreatingNewCustomer ? newCustomerForm.secondary_mobile_no.trim() : selectedCustomerDetails?.secondary_mobile_no || '',
                    email: isCreatingNewCustomer ? newCustomerForm.email.trim() : selectedCustomerDetails?.email || '',
                    location: isCreatingNewCustomer ? newCustomerForm.location.trim() : selectedCustomerDetails?.location || '',
                    pincode: isCreatingNewCustomer ? newCustomerForm.pincode.trim() : selectedCustomerDetails?.pincode || ''
                },
                vehicle_count: Number(vehicleCount),
                vehicles: vehicleWorkflowData,
                activate_later: Boolean(isCreatingNewCustomer && newCustomerForm.activate_later)
            } : null;
            const requestWorkflowData = customerWorkflowData ||
                ((courierToPerson === 'Dealer' || courierToPerson === 'Technician') && (hasPaymentData || isEdit)
                    ? { payment_workflow: paymentWorkflowData }
                    : null);
            const payload = {
                courier_to_person: courierToPerson,
                dealer_id: courierToPerson === 'Dealer' ? Number(selectedDealer) : null,
                technician_id: courierToPerson === 'Technician' ? Number(selectedTechnician) : null,
                customer_id: isCreatingNewCustomer ? null : (courierToPerson === 'Customer' ? Number(selectedCustomer) : null),
                is_new_customer: isCreatingNewCustomer,
                username: isCreatingNewCustomer ? newCustomerForm.username.trim() : null,
                primary_mobile_no: isCreatingNewCustomer ? newCustomerForm.primary_mobile_no.trim() : null,
                activate_later_edit: activateLaterEdit,
                new_customer_data: requestWorkflowData,
                asset_type: assetType,
                device_count: (assetType === 'device' || assetType === 'both') ? numDeviceCount : 1,
                devices: devicesPayload,
                device_model_id: devicesPayload.length > 0 ? devicesPayload[0].device_model_id : null,
                device_id: devicesPayload.length > 0 ? devicesPayload[0].device_id : null,
                sim_count: (assetType === 'sim' || assetType === 'both') ? numSimCount : 1,
                sims: simsPayload,
                sim_type: simsPayload.length > 0 ? simsPayload[0].sim_type : null,
                sim_id: simsPayload.length > 0 ? simsPayload[0].sim_id : null,
                software: software,
                request_date: courierDate || getTodayDate(),
                courier_date: courierDate || getTodayDate(),
                notes: notes,
                ...addressPayload,
                ...paymentDetails
            };

            let res;
            if (isEdit) {
                payload.id = editData.id;
                res = await api.post('/courier/update.php', payload);
            } else {
                res = await api.post('/courier/create.php', payload);
            }

            if (res.data?.success) {
                if (!isEdit) {
                    clearCourierCreateDraft();
                }
                onClose();
                if (onSuccess) onSuccess();
            } else {
                triggerError(res.data?.message || 'Failed to save courier request');
            }
        } catch (err) {
            triggerError(err.response?.data?.message || 'An error occurred while saving courier request');
        } finally {
            setSaving(false);
        }
    };

    if (!isOpen) return null;

    return (
        <Modal
            isOpen={isOpen}
            onClose={onClose}
            title={activateLaterEdit
                ? `Edit Activate Later Request (${editData?.request_code || ''})`
                : (isEdit ? `Edit Courier Request (${editData?.request_code || ''})` : "Courier Request")}
            maxWidth={isCreatingNewCustomer ? "960px" : "920px"}
        >
            <div style={{ maxHeight: '78vh', overflowY: 'auto', paddingRight: '4px' }}>
                <form
                    ref={courierFormRef}
                    onSubmit={handleSubmit}
                    onKeyDown={(event) => {
                        if (
                            event.target?.type === 'number'
                            && (event.key === 'ArrowUp' || event.key === 'ArrowDown')
                        ) {
                            event.preventDefault();
                        }
                    }}
                    className="courier-modal-form"
                >
                    
                    {error && <div className="alert alert-danger mb-3">{error}</div>}
                    {activateLaterEdit && (
                        <div className="alert alert-info mb-3">
                            Update the customer, vehicle, installation, payment, or delivery details below. Adding a username and saving submits the request for customer verification.
                        </div>
                    )}
                    {isApproved && (
                        <div className="alert alert-info mb-3">
                            {activateLaterEdit
                                ? 'Courier recipient and allocated assets are already fixed and cannot be changed here.'
                                : isVerificationLinked
                                ? (isApproved
                                    ? 'This request is linked to customer verification. Saving reopens it for Admin review; existing customer data stays in place until approval, and recipient and assets cannot be changed here.'
                                    : 'This request is linked to customer verification. Saving updates the pending verification for Admin review; recipient and assets cannot be changed here.')
                                : 'Saving this edit will send the request back for Admin approval. Existing allocations stay unchanged until approval.'}
                        </div>
                    )}

                    <section className="card p-3 mb-3 bg-light border">
                    <h6 className="font-weight-bold text-primary mb-3">Recipient Details</h6>
                    <div className="form-group mb-3">
                        <label className="form-label font-weight-bold">
                            Recipient Type <span className="text-danger">*</span>
                        </label>
                        <select
                            className="form-control"
                            value={courierToPerson}
                            onChange={(e) => handleRecipientTypeChange(e.target.value)}
                            disabled={(isEdit && (!isApproved || isVerificationLinked || activateLaterEdit)) || saving}
                        >
                            {personOptions.map((opt) => (
                                <option key={opt.value} value={opt.value}>
                                    {opt.label}
                                </option>
                            ))}
                        </select>
                    </div>

                    {courierToPerson === 'Dealer' && (
                        <div className="form-group mb-3">
                            <label className="form-label font-weight-bold">
                                Select Dealer <span className="text-danger">*</span>
                            </label>
                            <SearchableDropdown
                                options={dealerOptions}
                                value={selectedDealer}
                                onChange={(val) => {
                                    setSelectedDealer(val);
                                    populateDeliveryAddress('Dealer', val);
                                }}
                                placeholder="Search & select dealer..."
                                disabled={(isEdit && (!isApproved || isVerificationLinked || activateLaterEdit)) || saving}
                            />
                        </div>
                    )}

                    {courierToPerson === 'Technician' && (
                        <div className="form-group mb-3">
                            <label className="form-label font-weight-bold">
                                Select Technician <span className="text-danger">*</span>
                            </label>
                            <SearchableDropdown
                                options={technicianOptions}
                                value={selectedTechnician}
                                onChange={(val) => {
                                    setSelectedTechnician(val);
                                    populateDeliveryAddress('Technician', val);
                                }}
                                placeholder="Search & select technician..."
                                disabled={(isEdit && (!isApproved || isVerificationLinked || activateLaterEdit)) || saving}
                            />
                        </div>
                    )}

                    {courierToPerson === 'Customer' && (
                        <div className="form-group mb-3">
                            <label className="form-label font-weight-bold">
                                Select Customer <span className="text-danger">*</span>
                            </label>
                            <SearchableDropdown
                                options={customerOptions}
                                value={selectedCustomer}
                                onChange={handleCustomerSelection}
                                onSearchChange={handleCustomerSearch}
                                loading={customerLookupLoading}
                                placeholder="Search & select customer or create new..."
                                disabled={(isEdit && (!isApproved || isVerificationLinked || activateLaterEdit)) || saving}
                            />
                        </div>
                    )}
                    </section>

                    {/* ======================================================
                        NEW CUSTOMER CREATION FLOW SECTIONS
                    ====================================================== */}
                    {showPaymentWorkflowSections && (
                        <div className="new-customer-courier-sections mb-4">
                            {showCustomerWorkflowSections && <>
                            
                            {/* SECTION 1: BASIC CUSTOMER INFORMATION */}
                            <div className="card p-3 mb-3 border shadow-sm" style={{ backgroundColor: '#f8fafc', borderColor: '#cbd5e1' }}>
                                <div className="d-flex align-items-center gap-2 mb-3 text-primary font-weight-bold" style={{ fontSize: '15px' }}>
                                    <UserPlus size={18} />
                                    <span>STEP 1 – BASIC CUSTOMER INFORMATION</span>
                                </div>
                                {isCreatingNewCustomer ? (
                                    <div className="row">
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">
                                            Platform <span className="text-danger">*</span>
                                        </label>
                                        <select
                                            className="form-control"
                                            value={newCustomerForm.platform_id || ''}
                                            onChange={(event) => setNewCustomerForm((previous) => ({
                                                ...previous,
                                                platform_id: event.target.value
                                            }))}
                                            disabled={saving || activateLaterEdit}
                                        >
                                            <option value="">Select Platform</option>
                                            {platformsList.map((platform) => (
                                                <option key={platform.id} value={platform.id}>{platform.name}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">
                                            Username {(!newCustomerForm.activate_later || activateLaterEdit) && <span className="text-danger">*</span>}
                                        </label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="username"
                                            placeholder="Enter username"
                                            value={newCustomerForm.username}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                            required={!newCustomerForm.activate_later || activateLaterEdit}
                                        />
                                        {activateLaterEdit ? (
                                            <small className="form-text text-muted mt-2">
                                                Username is required to submit this request for verification.
                                            </small>
                                        ) : <div className="form-check mt-2">
                                            <input
                                                className="form-check-input"
                                                type="checkbox"
                                                id="courier-activate-later"
                                                name="activate_later"
                                                checked={Boolean(newCustomerForm.activate_later)}
                                                onChange={handleNewCustomerChange}
                                                disabled={saving}
                                            />
                                            <label className="form-check-label small" htmlFor="courier-activate-later">
                                                Activate later (add username after courier reaches)
                                            </label>
                                        </div>}
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">
                                            Primary Mobile No <span className="text-danger">*</span>
                                        </label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="primary_mobile_no"
                                            placeholder="10 digit mobile number"
                                            value={newCustomerForm.primary_mobile_no}
                                            onChange={handleNewCustomerChange}
                                            maxLength={10}
                                            disabled={saving}
                                            required
                                        />
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Secondary Mobile No</label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="secondary_mobile_no"
                                            placeholder="10 digit mobile number (optional)"
                                            value={newCustomerForm.secondary_mobile_no}
                                            onChange={handleNewCustomerChange}
                                            maxLength={10}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Email</label>
                                        <input
                                            type="email"
                                            className="form-control"
                                            name="email"
                                            placeholder="Enter email address"
                                            value={newCustomerForm.email}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">
                                            Location <span className="text-danger">*</span>
                                        </label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="location"
                                            placeholder="Enter location"
                                            value={newCustomerForm.location}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">
                                            Pincode <span className="text-danger">*</span>
                                        </label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="pincode"
                                            placeholder="6 digit pincode"
                                            value={newCustomerForm.pincode}
                                            onChange={handleNewCustomerChange}
                                            maxLength={6}
                                            disabled={saving}
                                        />
                                    </div>
                                    </div>
                                ) : (
                                    <div className="row">
                                        <div className="col-md-6 mb-3">
                                            <label className="form-label small font-weight-bold">
                                                Platform <span className="text-danger">*</span>
                                            </label>
                                            <select className="form-control" value={selectedCustomerDetails?.platform_id || ''} disabled>
                                                <option value="">Customer has no Platform</option>
                                                {platformsList.map((platform) => (
                                                    <option key={platform.id} value={platform.id}>{platform.name}</option>
                                                ))}
                                            </select>
                                        </div>
                                        <div className="col-md-6 mb-3">
                                            <label className="form-label small font-weight-bold">Customer Username</label>
                                            <input className="form-control" value={selectedCustomerDetails?.username || ''} readOnly />
                                        </div>
                                        <div className="col-md-6 mb-3">
                                            <label className="form-label small font-weight-bold">Primary Mobile No</label>
                                            <input className="form-control" value={selectedCustomerDetails?.mobile_no || ''} readOnly />
                                        </div>
                                        <div className="col-md-6 mb-3">
                                            <label className="form-label small font-weight-bold">Secondary Mobile No</label>
                                            <input className="form-control" value={selectedCustomerDetails?.secondary_mobile_no || ''} readOnly />
                                        </div>
                                        <div className="col-md-6 mb-3">
                                            <label className="form-label small font-weight-bold">Email</label>
                                            <input className="form-control" value={selectedCustomerDetails?.email || ''} readOnly />
                                        </div>
                                        <div className="col-md-6 mb-3">
                                            <label className="form-label small font-weight-bold">Location</label>
                                            <input className="form-control" value={selectedCustomerDetails?.location || ''} readOnly />
                                        </div>
                                        <div className="col-md-6 mb-3">
                                            <label className="form-label small font-weight-bold">Pincode</label>
                                            <input className="form-control" value={selectedCustomerDetails?.pincode || ''} readOnly />
                                        </div>
                                    </div>
                                )}
                            </div>

                            <div className="card p-3 mb-3 border shadow-sm" style={{ backgroundColor: '#f8fafc', borderColor: '#cbd5e1' }}>
                                <label className="form-label font-weight-bold">
                                    Total Vehicle Count <span className="text-danger">*</span>
                                </label>
                                <input
                                    type="number"
                                    min="1"
                                    step="1"
                                    className="form-control"
                                    value={vehicleCount}
                                    onChange={(event) => handleVehicleCountChange(event.target.value)}
                                    onKeyDown={(event) => {
                                        if (['.', '-', 'e', 'E', '+'].includes(event.key)) event.preventDefault();
                                    }}
                                    disabled={saving}
                                />
                                {isExistingCustomer && existingCustomerVehicles.length > 0 && (
                                    <div className="small text-muted mt-2">
                                        Existing vehicles: {existingCustomerVehicles.map((vehicle) => vehicle.vehicle_no).filter(Boolean).join(', ')}
                                    </div>
                                )}
                            </div>
                            {vehicleForms.map((vehicle, index) => (
                                <CourierVehicleWorkflow
                                    key={vehicle.vehicle_record_id || index}
                                    vehicle={vehicle}
                                    index={index}
                                    saving={saving}
                                    isCreatingNewCustomer={isCreatingNewCustomer}
                                    vehicleTypesList={vehicleTypesList}
                                    deviceModels={deviceModels}
                                    validitiesList={validitiesList}
                                    techniciansList={techniciansList}
                                    dealersList={dealersList}
                                    closureUsersList={closureUsersList}
                                    currentUserId={currentUserId}
                                    currentUserName={currentUserName}
                                    isEmployeeRole={isEmployeeRole}
                                    disableVehicleIdentifiers={isEmployeeRole}
                                    isReplacementCourier={isReplacementCourierEdit}
                                    replacementSubmitterName={replacementSubmitterName}
                                    paymentModes={PAYMENT_MODES}
                                    onChange={handleVehicleChange}
                                    onTransactionChange={handleVehicleTransactionChange}
                                    onAddTransaction={addVehicleTransaction}
                                    onRemoveTransaction={removeVehicleTransaction}
                                    onLookupTransaction={lookupVehicleTransaction}
                                />
                            ))}
                            </>}
                            {!showCustomerWorkflowSections && <>
                            {/* SECTION 2: VEHICLE DETAILS */}
                            <div hidden={!showCustomerWorkflowSections} className="card p-3 mb-3 border shadow-sm" style={{ backgroundColor: '#f8fafc', borderColor: '#cbd5e1' }}>
                                <div className="d-flex align-items-center gap-2 mb-3 text-primary font-weight-bold" style={{ fontSize: '15px' }}>
                                    <Car size={18} />
                                    <span>STEP 2 – VEHICLE DETAILS</span>
                                </div>
                                <div className="row">
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Vehicle No</label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="vehicle_no"
                                            placeholder="e.g. TN01AB1234"
                                            value={newCustomerForm.vehicle_no}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Vehicle Type</label>
                                        <select
                                            className="form-control"
                                            name="vehicle_type_id"
                                            value={newCustomerForm.vehicle_type_id}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        >
                                            <option value="">Select Vehicle Type</option>
                                            {vehicleTypesList.map(v => (
                                                <option key={v.id} value={v.id}>{v.name}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Device Model</label>
                                        <select
                                            className="form-control"
                                            name="vehicle_device_model_id"
                                            value={newCustomerForm.vehicle_device_model_id}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        >
                                            <option value="">Select Device Model</option>
                                            {deviceModels.map(m => (
                                                <option key={m.id} value={m.id}>{m.name}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">IMEI No</label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="vehicle_imei_no"
                                            placeholder="15 digit IMEI"
                                            value={newCustomerForm.vehicle_imei_no}
                                            onChange={handleNewCustomerChange}
                                            maxLength={15}
                                            disabled={saving || isEmployeeRole}
                                        />
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">SIM No 1</label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="vehicle_sim_no_1"
                                            placeholder="SIM No 1"
                                            value={newCustomerForm.vehicle_sim_no_1}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving || isEmployeeRole}
                                        />
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">SIM No 2</label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="vehicle_sim_no_2"
                                            placeholder="SIM No 2 (optional)"
                                            value={newCustomerForm.vehicle_sim_no_2}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving || isEmployeeRole}
                                        />
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Validity</label>
                                        <select
                                            className="form-control"
                                            name="validity_id"
                                            value={newCustomerForm.validity_id}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        >
                                            <option value="">Select Validity</option>
                                            {validitiesList.map(val => (
                                                <option key={val.id} value={val.id}>{val.label}</option>
                                            ))}
                                        </select>
                                    </div>
                                </div>
                            </div>

                            {/* SECTION 3: INSTALLATION DETAILS */}
                            <div hidden={!showCustomerWorkflowSections} className="card p-3 mb-3 border shadow-sm" style={{ backgroundColor: '#f8fafc', borderColor: '#cbd5e1' }}>
                                <div className="d-flex align-items-center gap-2 mb-3 text-primary font-weight-bold" style={{ fontSize: '15px' }}>
                                    <Wrench size={18} />
                                    <span>STEP 3 – INSTALLATION DETAILS</span>
                                </div>
                                <div className="row">
                                    {isCreatingNewCustomer && <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Installation Type</label>
                                        <select
                                            className="form-control"
                                            name="installation_person_type"
                                            value={newCustomerForm.installation_person_type}
                                            disabled={saving}
                                        >
                                            <option value="Direct">Direct</option>
                                        </select>
                                    </div>}
                                    {isExistingCustomer && <>
                                        <div className="col-md-6 mb-3">
                                            <label className="form-label small font-weight-bold">Installation Type</label>
                                            <select
                                                className="form-control"
                                                name="installation_person_type"
                                                value={newCustomerForm.installation_person_type}
                                                onChange={(event) => setNewCustomerForm((prev) => ({
                                                    ...prev,
                                                    installation_person_type: event.target.value,
                                                    installation_person_id: ''
                                                }))}
                                                disabled={saving}
                                            >
                                                <option value="Direct">Direct</option>
                                                <option value="Technician">Technician</option>
                                                <option value="Onsite Dealer">Onsite Dealer</option>
                                                <option value="Offsite Dealer">Offsite Dealer</option>
                                            </select>
                                        </div>
                                        {newCustomerForm.installation_person_type !== 'Direct' && (
                                            <div className="col-md-6 mb-3">
                                                <label className="form-label small font-weight-bold">Select Installation Person</label>
                                                <select
                                                    className="form-control"
                                                    name="installation_person_id"
                                                    value={newCustomerForm.installation_person_id}
                                                    onChange={handleNewCustomerChange}
                                                    disabled={saving}
                                                >
                                                    <option value="">Select Person</option>
                                                    {(newCustomerForm.installation_person_type === 'Technician'
                                                        ? techniciansList.map((technician) => ({
                                                            id: technician.id,
                                                            name: technician.technician_name
                                                        }))
                                                        : dealersList
                                                            .filter((dealer) => String(dealer.installation_status || '').toLowerCase() ===
                                                                (newCustomerForm.installation_person_type === 'Onsite Dealer' ? 'onsite' : 'offsite'))
                                                            .map((dealer) => ({ id: dealer.id, name: dealer.dealer_name }))
                                                    ).map((person) => (
                                                        <option key={person.id} value={person.id}>{person.name}</option>
                                                    ))}
                                                </select>
                                            </div>
                                        )}
                                    </>}
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Installation Date</label>
                                        <DateInput
                                            className="form-control"
                                            value={newCustomerForm.installation_date}
                                            onChange={(val) => setNewCustomerForm(prev => ({ ...prev, installation_date: val }))}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Lead Closure By</label>
                                        <select
                                            className="form-control"
                                            name="lead_closure_by_user_id"
                                            value={isEmployeeRole
                                                ? String(currentUserId || '')
                                                : newCustomerForm.lead_closure_by_user_id}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving || isEmployeeRole}
                                        >
                                            <option value="">Select User</option>
                                            {isEmployeeRole && currentUserId && !closureUsersList.some((user) => String(user.id) === String(currentUserId)) && (
                                                <option value={currentUserId}>{currentUserName}</option>
                                            )}
                                            {closureUsersList.map(user => (
                                                <option key={user.id} value={user.id}>{user.employee_name || user.username}</option>
                                            ))}
                                        </select>
                                    </div>
                                </div>
                            </div>

                            {/* SECTION 4: PAYMENT – PART 1 */}
                            <div className="card p-3 mb-3 border shadow-sm" style={{ backgroundColor: '#f8fafc', borderColor: '#cbd5e1' }}>
                                <div className="d-flex align-items-center gap-2 mb-3 text-primary font-weight-bold" style={{ fontSize: '15px' }}>
                                    <CreditCard size={18} />
                                    <span>STEP 4 – PAYMENT (PART 1)</span>
                                </div>
                                <div className="row">
                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">Total Sale Amount</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            className={`form-control${paymentMismatchError ? ' is-invalid' : ''}`}
                                            name="totalSaleAmount"
                                            placeholder="Enter amount"
                                            value={newCustomerForm.totalSaleAmount}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">Payment Mode</label>
                                        <select
                                            className="form-control"
                                            name="payment_step4_mode"
                                            value={newCustomerForm.payment_step4_mode}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        >
                                            <option value="">Select Mode</option>
                                            {PAYMENT_MODES.map(m => (
                                                <option key={m} value={m}>{m}</option>
                                            ))}
                                        </select>
                                    </div>
                                </div>
                                {paymentMismatchError && (
                                    <div className="alert alert-danger py-2 mb-0" role="alert">
                                        {paymentMismatchError}
                                    </div>
                                )}
                                {!showCustomerWorkflowSections && (
                                    <CourierPaymentTransactionEntries
                                        entries={paymentTransactions}
                                        saving={saving}
                                        paymentModes={PAYMENT_MODES}
                                        onChange={handlePaymentTransactionChange}
                                        onAdd={addPaymentTransaction}
                                        onRemove={removePaymentTransaction}
                                        onLookup={lookupPaymentTransaction}
                                    />
                                )}
                            </div>

                            {/* SECTION 5: PAYMENT DETAILS – PART 2 */}
                            <div className="card p-3 mb-3 border shadow-sm" style={{ backgroundColor: '#f8fafc', borderColor: '#cbd5e1' }}>
                                <div className="d-flex align-items-center gap-2 mb-3 text-primary font-weight-bold" style={{ fontSize: '15px' }}>
                                    <DollarSign size={18} />
                                    <span>STEP 5 – PAYMENT DETAILS (PART 2)</span>
                                </div>
                                <div className="row">
                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">Device Charge</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            className={`form-control${paymentMismatchError ? ' is-invalid' : ''}`}
                                            name="deviceCharge"
                                            placeholder="0.00"
                                            value={newCustomerForm.deviceCharge}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">Software Charge</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            className={`form-control${paymentMismatchError ? ' is-invalid' : ''}`}
                                            name="softwareCharge"
                                            placeholder="0.00"
                                            value={newCustomerForm.softwareCharge}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">Technician Charge</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            className={`form-control${paymentMismatchError ? ' is-invalid' : ''}`}
                                            name="technicianCharge"
                                            placeholder="0.00"
                                            value={newCustomerForm.technicianCharge}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">SIM Charge</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            className={`form-control${paymentMismatchError ? ' is-invalid' : ''}`}
                                            name="simCharge"
                                            placeholder="0.00"
                                            value={newCustomerForm.simCharge}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">Courier Charge</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            className={`form-control${paymentMismatchError ? ' is-invalid' : ''}`}
                                            name="courierCharge"
                                            placeholder="0.00"
                                            value={newCustomerForm.courierCharge}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">Total Amount</label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="totalAmount"
                                            placeholder="0.00"
                                            value={calculatePaymentTotals(newCustomerForm).totalAmount}
                                            readOnly
                                        />
                                    </div>

                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">Amount Paid</label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            className="form-control"
                                            name="amountPaid"
                                            placeholder="0.00"
                                            value={newCustomerForm.amountPaid}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        />
                                    </div>
                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">Amount Pending</label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="amountPending"
                                            placeholder="0.00"
                                            value={calculatePaymentTotals(newCustomerForm).amountPending}
                                            readOnly
                                            style={{ backgroundColor: '#f1f5f9' }}
                                        />
                                    </div>
                                    <div className="col-md-4 mb-3">
                                        <label className="form-label small font-weight-bold">Payment Status</label>
                                        <select
                                            className="form-control"
                                            name="paymentStatus"
                                            value={calculatePaymentTotals(newCustomerForm).paymentStatus}
                                            disabled
                                        >
                                            <option value="Paid">Paid</option>
                                            <option value="Partially Paid">Partially Paid</option>
                                            <option value="Not Paid">Not Paid</option>
                                            <option value="Pending">Pending</option>
                                        </select>
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Payment Mode (Part 2)</label>
                                        <select
                                            className="form-control"
                                            name="payment_step5_mode"
                                            value={newCustomerForm.payment_step5_mode}
                                            onChange={handleNewCustomerChange}
                                            disabled={saving}
                                        >
                                            <option value="">Select Mode</option>
                                            {PAYMENT_MODES.map(m => (
                                                <option key={m} value={m}>{m}</option>
                                            ))}
                                        </select>
                                    </div>
                                    <div className="col-md-6 mb-3">
                                        <label className="form-label small font-weight-bold">Transaction ID (Part 2)</label>
                                        <input
                                            type="text"
                                            className="form-control"
                                            name="payment_step5_transaction_id"
                                            placeholder="Transaction ID"
                                            value={newCustomerForm.payment_step5_transaction_id}
                                            onChange={handleNewCustomerChange}
                                            inputMode="numeric"
                                            maxLength={6}
                                            pattern="[0-9]{6}"
                                            disabled={saving}
                                        />
                                    </div>
                                </div>
                            </div>

                            </>}
                        </div>
                    )}

                    <section className="card p-3 mb-3 bg-light border">
                        <div className="d-flex align-items-center gap-2 mb-3">
                            <MapPin size={18} className="text-primary" />
                            <h6 className="font-weight-bold text-primary mb-0">Delivery Address</h6>
                        </div>
                        <div className="row">
                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">Recipient Type</label>
                                <select className="form-control" value={courierToPerson} disabled>
                                    {personOptions.map((option) => (
                                        <option key={option.value} value={option.value}>{option.label}</option>
                                    ))}
                                </select>
                            </div>
                            {courierToPerson === 'Customer' && selectedCustomer && (
                                <div className="col-12 mb-3">
                                    <label className="d-inline-flex align-items-center gap-2">
                                        <input
                                            type="checkbox"
                                            checked={sameAsCustomerDetailsAddress}
                                            onChange={handleSameAsCustomerDetailsAddressChange}
                                            disabled={saving}
                                        />
                                        <span>Same as Customer Details Address</span>
                                    </label>
                                </div>
                            )}
                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">
                                    Recipient Name <span className="text-danger">*</span>
                                </label>
                                <input
                                    className="form-control"
                                    name="delivery_recipient_name"
                                    value={deliveryAddress.delivery_recipient_name || (isCreatingNewCustomer ? newCustomerForm.username : '')}
                                    onChange={updateDeliveryAddress}
                                    disabled={saving}
                                />
                            </div>
                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">
                                    Mobile Number <span className="text-danger">*</span>
                                </label>
                                <input
                                    className="form-control"
                                    name="delivery_mobile_no"
                                    value={deliveryAddress.delivery_mobile_no || (isCreatingNewCustomer ? newCustomerForm.primary_mobile_no : '')}
                                    onChange={updateDeliveryAddress}
                                    maxLength={20}
                                    disabled={saving}
                                />
                            </div>
                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">
                                    Address Line 1 <span className="text-danger">*</span>
                                </label>
                                <input className="form-control" name="delivery_address_line1" value={deliveryAddress.delivery_address_line1} onChange={updateDeliveryAddress} disabled={saving} />
                            </div>
                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">Address Line 2</label>
                                <input className="form-control" name="delivery_address_line2" value={deliveryAddress.delivery_address_line2} onChange={updateDeliveryAddress} disabled={saving} />
                            </div>
                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">
                                    City <span className="text-danger">*</span>
                                </label>
                                <input className="form-control" name="delivery_city" value={deliveryAddress.delivery_city} onChange={updateDeliveryAddress} disabled={saving || sameAsCustomerDetailsAddress} />
                            </div>
                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">District</label>
                                <input className="form-control" name="delivery_district" value={deliveryAddress.delivery_district} onChange={updateDeliveryAddress} disabled={saving} />
                            </div>
                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">
                                    State <span className="text-danger">*</span>
                                </label>
                                <input className="form-control" name="delivery_state" value={deliveryAddress.delivery_state} onChange={updateDeliveryAddress} disabled={saving} />
                            </div>
                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">
                                    PIN Code <span className="text-danger">*</span>
                                </label>
                                <input className="form-control" name="delivery_pincode" value={deliveryAddress.delivery_pincode} onChange={updateDeliveryAddress} maxLength={6} inputMode="numeric" disabled={saving || sameAsCustomerDetailsAddress} />
                            </div>
                            <div className="col-12 mb-0">
                                <label className="form-label font-weight-bold">Delivery Notes</label>
                                <textarea className="form-control" name="delivery_notes" rows="2" value={deliveryAddress.delivery_notes} onChange={updateDeliveryAddress} disabled={saving} />
                            </div>
                        </div>
                    </section>

                    <h6 className="font-weight-bold text-primary mb-3">Device Allocation</h6>
                    {isSupportedPerson && (
                        <div className="form-group mb-3">
                            <label className="form-label font-weight-bold">
                                What are you allocating? <span className="text-danger">*</span>
                            </label>
                            <select
                                className="form-control"
                                value={assetType}
                                onChange={(e) => {
                                    setAssetType(e.target.value);
                                }}
                                disabled={isVerificationLinked || activateLaterEdit || saving}
                            >
                                {assetTypeOptions.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}

                    {/* ======================================================
                        4. DEVICE ALLOCATION SECTION (DYNAMIC ROWS)
                    ====================================================== */}
                    {isSupportedPerson && (assetType === 'device' || assetType === 'both') && (
                        <div className="card p-3 mb-3 bg-light border">
                            <h6 className="font-weight-bold mb-3 text-primary">DEVICE ALLOCATION</h6>
                            
                            <div className="form-group mb-3">
                                <label className="form-label font-weight-bold">
                                    Device Count <span className="text-danger">*</span>
                                </label>
                                <input
                                    type="number"
                                    min="1"
                                    step="1"
                                    className="form-control"
                                    value={deviceCount}
                                    onChange={(e) => {
                                        const val = e.target.value;
                                        handleDeviceCountChange(val);
                                    }}
                                    onKeyDown={(e) => {
                                        if (['.', '-', 'e', 'E', '+'].includes(e.key)) {
                                            e.preventDefault();
                                        }
                                    }}
                                    disabled={isVerificationLinked || activateLaterEdit || saving}
                                />
                            </div>

                            {deviceRows.map((row, index) => {
                                const selectedInOtherRows = deviceRows
                                    .filter((r, idx) => idx !== index && r.device_id)
                                    .map(r => String(r.device_id));

                                let rowImeiOptions = allAvailableImeis
                                    .filter(item => 
                                        String(item.device_model_id) === String(row.device_model_id) &&
                                        (!selectedInOtherRows.includes(String(item.id)) || String(item.id) === String(row.device_id))
                                    )
                                    .map(item => ({
                                        value: String(item.id),
                                        label: item.imei_no
                                    }));

                                if (editData && editData.device_id && editData.imei_no && String(editData.device_model_id) === String(row.device_model_id) && index === 0) {
                                    if (!rowImeiOptions.some(opt => opt.value === String(editData.device_id))) {
                                        rowImeiOptions.unshift({
                                            value: String(editData.device_id),
                                            label: `${editData.imei_no} (${isApproved ? 'Current Allocation' : 'Current Reserved'})`
                                        });
                                    }
                                }

                                return (
                                    <div key={row.id || index} className="p-2 mb-3 bg-white rounded border">
                                        <div className="font-weight-bold text-secondary mb-2">Device {index + 1}</div>
                                        <div className="row">
                                            <div className="col-md-6 mb-2">
                                                <label className="form-label font-weight-bold small">
                                                    Device Model <span className="text-danger">*</span>
                                                </label>
                                                <SearchableDropdown
                                                    options={deviceModels.map(m => ({ value: String(m.id), label: m.name }))}
                                                    value={row.device_model_id}
                                                    onChange={(val) => handleRowDeviceModelChange(index, val)}
                                                    placeholder="Select Device Model"
                                                    disabled={isVerificationLinked || activateLaterEdit || saving}
                                                />
                                            </div>

                                            {isEmployeeRole && courierToPerson === 'Customer' ? (
                                                <div className="col-md-6 mb-2 d-flex align-items-end">
                                                    <small className="text-muted">Approver will select the IMEI while editing this request.</small>
                                                </div>
                                            ) : (
                                                <div className="col-md-6 mb-2">
                                                    <label className="form-label font-weight-bold small">
                                                        IMEI No <span className="text-danger">*</span>
                                                    </label>
                                                    {!row.device_model_id ? (
                                                        <div className="text-muted small mt-2">Select Device Model first</div>
                                                    ) : (
                                                        <SearchableDropdown
                                                            options={rowImeiOptions}
                                                            value={row.device_id}
                                                            onChange={(val) => handleRowDeviceIdChange(index, val)}
                                                            placeholder={rowImeiOptions.length === 0 ? "No available IMEIs" : "Search & select IMEI"}
                                                            disabled={isVerificationLinked || activateLaterEdit || saving || rowImeiOptions.length === 0}
                                                        />
                                                    )}
                                                </div>
                                            )}
                                            {showCustomerWorkflowSections && (
                                                <div className="col-md-6 mb-2">
                                                    <label className="form-label font-weight-bold small">Assign to Vehicle *</label>
                                                    <select
                                                        className="form-control"
                                                        value={row.vehicle_index}
                                                        onChange={(event) => setDeviceRows((previous) => previous.map((item, rowIndex) => (
                                                            rowIndex === index ? { ...item, vehicle_index: Number(event.target.value) } : item
                                                        )))}
                                                        disabled={activateLaterEdit || saving}
                                                    >
                                                        {vehicleForms.map((vehicle, vehicleIndex) => (
                                                            <option key={vehicleIndex} value={vehicleIndex}>
                                                                Vehicle {vehicleIndex + 1}{vehicle.vehicle_no ? ` — ${vehicle.vehicle_no}` : ''}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}

                    {/* ======================================================
                        5. SIM ALLOCATION SECTION (DYNAMIC ROWS)
                    ====================================================== */}
                    {isSupportedPerson && (assetType === 'sim' || assetType === 'both') && (
                        <div className="card p-3 mb-3 bg-light border">
                            <h6 className="font-weight-bold mb-3 text-primary">SIM ALLOCATION</h6>
                            
                            <div className="form-group mb-3">
                                <label className="form-label font-weight-bold">
                                    SIM Count <span className="text-danger">*</span>
                                </label>
                                <input
                                    type="number"
                                    min="1"
                                    step="1"
                                    className="form-control"
                                    value={simCount}
                                    onChange={(e) => {
                                        const val = e.target.value;
                                        handleSimCountChange(val);
                                    }}
                                    onKeyDown={(e) => {
                                        if (['.', '-', 'e', 'E', '+'].includes(e.key)) {
                                            e.preventDefault();
                                        }
                                    }}
                                    disabled={isVerificationLinked || activateLaterEdit || saving}
                                />
                            </div>

                            {simRows.map((row, index) => {
                                const selectedInOtherRows = simRows
                                    .filter((r, idx) => idx !== index && r.sim_id)
                                    .map(r => String(r.sim_id));

                                let rowSimOptions = allAvailableSims
                                    .filter(item => 
                                        String(item.sim_type).toLowerCase() === String(row.sim_type).toLowerCase() &&
                                        (!selectedInOtherRows.includes(String(item.id)) || String(item.id) === String(row.sim_id))
                                    )
                                    .map(item => ({
                                        value: String(item.id),
                                        label: item.sim_no
                                    }));

                                if (editData && editData.sim_id && editData.sim_no && String(editData.sim_type).toLowerCase() === String(row.sim_type).toLowerCase() && index === 0) {
                                    if (!rowSimOptions.some(opt => opt.value === String(editData.sim_id))) {
                                        rowSimOptions.unshift({
                                            value: String(editData.sim_id),
                                            label: `${editData.sim_no} (${isApproved ? 'Current Allocation' : 'Current Reserved'})`
                                        });
                                    }
                                }

                                return (
                                    <div key={row.id || index} className="p-2 mb-3 bg-white rounded border">
                                        <div className="font-weight-bold text-secondary mb-2">SIM {index + 1}</div>
                                        <div className="row">
                                            <div className="col-md-6 mb-2">
                                                <label className="form-label font-weight-bold small">
                                                    SIM Type <span className="text-danger">*</span>
                                                </label>
                                                <SearchableDropdown
                                                    options={simTypesList.map(t => ({ value: t, label: t }))}
                                                    value={row.sim_type}
                                                    onChange={(val) => handleRowSimTypeChange(index, val)}
                                                    placeholder="Select SIM Type"
                                                    disabled={isVerificationLinked || activateLaterEdit || saving}
                                                />
                                            </div>

                                            <div className="col-md-6 mb-2">
                                                <label className="form-label font-weight-bold small">
                                                    SIM No <span className="text-danger">*</span>
                                                </label>
                                                {!row.sim_type ? (
                                                    <div className="text-muted small mt-2">Select SIM Type first</div>
                                                ) : (
                                                    <SearchableDropdown
                                                        options={rowSimOptions}
                                                        value={row.sim_id}
                                                        onChange={(val) => handleRowSimIdChange(index, val)}
                                                        placeholder={rowSimOptions.length === 0 ? "No available SIMs" : "Search & select SIM No"}
                                                        disabled={isEmployeeRole || isVerificationLinked || activateLaterEdit || saving || rowSimOptions.length === 0}
                                                    />
                                                )}
                                                <label style={{ display: 'block', marginTop: '8px' }}>
                                                    <input
                                                        type="checkbox"
                                                        checked={Boolean(row.voice_sim)}
                                                        onChange={(event) => handleRowVoiceSimChange(index, event.target.checked)}
                                                        disabled={isVerificationLinked || activateLaterEdit || saving}
                                                    />
                                                    {' '}Voice SIM
                                                </label>
                                            </div>
                                            {showCustomerWorkflowSections && (
                                                <div className="col-md-6 mb-2">
                                                    <label className="form-label font-weight-bold small">Assign to Vehicle *</label>
                                                    <select
                                                        className="form-control"
                                                        value={row.vehicle_index}
                                                        onChange={(event) => setSimRows((previous) => previous.map((item, rowIndex) => (
                                                            rowIndex === index ? { ...item, vehicle_index: Number(event.target.value) } : item
                                                        )))}
                                                        disabled={activateLaterEdit || saving}
                                                    >
                                                        {vehicleForms.map((vehicle, vehicleIndex) => (
                                                            <option key={vehicleIndex} value={vehicleIndex}>
                                                                Vehicle {vehicleIndex + 1}{vehicle.vehicle_no ? ` — ${vehicle.vehicle_no}` : ''}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}

                    <section className="card p-3 mb-3 bg-light border">
                        <h6 className="font-weight-bold text-primary mb-3">Courier Details</h6>
                    {isSupportedPerson && (
                        <div className="row mb-3">
                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">
                                    Software {showCustomerWorkflowSections && <span className="text-danger">*</span>}
                                </label>
                                <SearchableDropdown
                                    options={availableSoftwareOptions}
                                    value={software}
                                    onChange={(val) => setSoftware(val)}
                                    placeholder="Select Software"
                                    disabled={saving || activateLaterEdit}
                                />
                            </div>

                            <div className="col-md-6 mb-3">
                                <label className="form-label font-weight-bold">
                                    Courier Date <span className="text-danger">*</span>
                                </label>
                                <DateInput
                                    className="form-control"
                                    value={courierDate}
                                    onChange={(val) => setCourierDate(val)}
                                    disabled={saving}
                                />
                            </div>

                            <div className="col-md-12 mb-3">
                                <label className="form-label font-weight-bold">Notes</label>
                                <textarea
                                    className="form-control"
                                    rows="2"
                                    placeholder="Enter notes..."
                                    value={notes}
                                    onChange={(e) => setNotes(e.target.value)}
                                    disabled={saving}
                                />
                            </div>
                        </div>
                    )}
                    </section>

                    {/* Modal Actions */}
                    <div className="d-flex justify-content-end gap-2 mt-4">
                        <button
                            type="button"
                            className="btn btn-secondary"
                            onClick={onClose}
                            disabled={saving}
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            className="btn btn-primary"
                            disabled={saving}
                        >
                            {saving ? 'Saving...' : isEdit ? 'Update Request' : 'Submit Courier Request'}
                        </button>
                    </div>

                </form>
            </div>
        </Modal>
    );
};

export default CourierModal;
