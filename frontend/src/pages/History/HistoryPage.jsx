import { useEffect, useState } from 'react';
import { Eye, RefreshCw, Search, RotateCcw, Download } from 'lucide-react';
import api from '../../services/api';
import Modal from '../../components/Modal/Modal';
import Pagination from '../../components/Pagination/Pagination';
import SearchableDropdown from '../../components/SearchableDropdown/SearchableDropdown';
import DateInput from '../../components/DateInput';
import { formatDateTime, formatDateValue, isDateKey } from '../../utils/date';
import { exportToExcel, exportToPDF } from '../../utils/export';
import './HistoryPage.css';

const emptyFilters = { search: '', module: '', action: '', date_from: '', date_to: '', changed_by: '' };
const DEFAULT_ACTIONS = [
    'Renewed', 'Assigned', 'Transferred', 'Added', 'Edited', 'Deleted', 'Archived', 'Unarchived',
    'Deactivated', 'Reactivated', 'Safe Custody', 'Payment Added', 'Approved', 'Rejected',
    'Settlement', 'Reset Password', 'Deactivate Login', 'View Password', 'Verification Submitted'
];
const FIELD_LABELS = {
    mobile_no: 'Mobile No', employee_name: 'Employee Name', primary_mobile_no: 'Primary Mobile No', secondary_mobile_no: 'Secondary Mobile No',
    role_id: 'Role', vehicle_no: 'Vehicle No', vehicle_type_id: 'Vehicle Type', imei_no: 'IMEI No', device_model_id: 'Device Model',
    sim_no_1: 'SIM No 1', sim_no_2: 'SIM No 2', installation_date: 'Installation Date', validity_months: 'Validity Months',
    platform_id: 'Platform', owner_id: 'Owner', owner: 'Owner', customer_id: 'Customer', customer: 'Customer', device_id: 'Device', device: 'Device', sim: 'SIM',
    lead_closure_id: 'Lead Closure', lead_closure_by_user_id: 'Lead Closure By', installation_person_id: 'Installation Person', record_snapshot: 'Record Snapshot',
    is_relay: 'Relay', is_mines: 'Mines',
    lead_closure_by_type: 'Lead Closure By Type',
    lead_closure_by_technician_id: 'Lead Closure Technician',
    transaction_type: 'Transaction Type',
    original_transaction_amount: 'Original Transaction Amount',
    allocation_amount: 'Allocated Transaction Amount',
    total_sale_amount: 'Total Sale Amount',
    payment_status: 'Payment Status',
    transaction_id: 'Transaction ID',
    payment_mode: 'Payment Mode',
    payment_amount: 'Total Amount',
    sim_no: 'SIM No',
    imei_no: 'IMEI No',
    customer_name: 'Customer',
    vehicle_no: 'Vehicle',
    current_sim_status: 'Current SIM Status',
    current_validity_months: 'Current Validity',
    current_next_renewal_date: 'Current Next Renewal Date',
    current_installation_date: 'Current Installation Date',
    renewal_id: 'Renewal ID',
    action_type: 'Action Type',
    validity_months: 'Validity Months',
    action_date: 'Action Date',
    reactivation_date: 'Reactivation Date',
    payment_entries: 'Payment Entries',
    review_payment_entries: 'Review Payment Entries'
};
const formatFullPayloadForExport = (payload) => {
    if (!payload || typeof payload !== 'object') return String(payload || '-');
    return Object.entries(payload).map(([key, value]) => {
        const label = fieldLabel(key);
        if (value && typeof value === 'object') {
            return `${label}:\n${JSON.stringify(formatStructuredDates(value, key), null, 2)}`;
        }
        return `${label}: ${displayValue(value, key)}`;
    }).join('\n');
};

const fieldLabel = (field) => FIELD_LABELS[field] || String(field || '').replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
const actionLabel = (action) => ({
    Create: 'Added',
    Edit: 'Edited',
    Delete: 'Deleted',
    Assign: 'Assigned',
    Transfer: 'Transferred',
    'Renew SIM': 'Renewed',
    'Deactivate SIM': 'Deactivated',
    'Reactivate SIM': 'Reactivated',
    Archive: 'Archived',
    Unarchive: 'Unarchived',
    'Payment Added': 'Payment Added',
    'Renewal Payment': 'Payment Added',
    Settlement: 'Settlement',
    'Reset Password': 'Reset Password',
    'Deactivate Login': 'Deactivated Login',
    'View Password': 'Viewed Password',
    'Safe Custody': 'Safe Custody',
    Approved: 'Approved',
    Rejected: 'Rejected',
    'Verification Submitted': 'Verification Submitted'
}[action] || action);
const inferredGroupAction = (group) => {
    if (group?.action) return group.action;
    const records = group?.records || [];
    const snapshot = records.find((record) => record.field_changed === 'record_snapshot');
    const parseSnapshot = (value) => {
        if (!value) return {};
        try { return typeof value === 'string' ? (JSON.parse(value) || {}) : value; }
        catch { return {}; }
    };
    const oldSnapshot = parseSnapshot(snapshot?.old_display_snapshot || snapshot?.old_value);
    const newSnapshot = parseSnapshot(snapshot?.new_display_snapshot || snapshot?.new_value);
    if (Object.prototype.hasOwnProperty.call(oldSnapshot, 'assigned_user_id')
        || Object.prototype.hasOwnProperty.call(newSnapshot, 'assigned_user_id')) {
        return oldSnapshot.assigned_user_id == null && newSnapshot.assigned_user_id != null
            ? 'Assign'
            : 'Transfer';
    }
    const oldStatus = String(oldSnapshot.sim_status || '');
    const newStatus = String(newSnapshot.sim_status || '');
    if (oldStatus !== newStatus) {
        if (newStatus === 'Renewed') return 'Renew SIM';
        if (newStatus === 'Deactive') return 'Deactivate SIM';
        if (oldStatus === 'Deactive' && newStatus === 'Active') return 'Reactivate SIM';
        if (newStatus === 'Safe Custody') return 'Safe Custody';
    }
    if (oldSnapshot.next_renewal_date !== newSnapshot.next_renewal_date) return 'Renew SIM';
    if (String(oldSnapshot.amount_paid ?? '') !== String(newSnapshot.amount_paid ?? '')
        || String(oldSnapshot.payment_mode ?? '') !== String(newSnapshot.payment_mode ?? '')
        || String(oldSnapshot.payment_date ?? '') !== String(newSnapshot.payment_date ?? '')) return 'Renewal Payment';
    return 'Edit';
};
const parseValue = (value) => {
    if (value === null || value === undefined || value === '') return null;
    try { return JSON.parse(value); } catch { return value; }
};
const formatStructuredDates = (value, key = '') => {
    if (Array.isArray(value)) return value.map((item) => formatStructuredDates(item, key));
    if (value && typeof value === 'object') {
        return Object.fromEntries(Object.entries(value).map(([childKey, childValue]) => [
            childKey,
            formatStructuredDates(childValue, childKey)
        ]));
    }
    return isDateKey(key) ? formatDateValue(value) : value;
};
const displayValue = (value, key = '') => {
    const parsed = parseValue(value);
    if (parsed === null) return '-';
    if (key === 'is_relay' || key === 'is_mines') {
        return String(parsed) === '1' || String(parsed).toLowerCase() === 'true' ? 'Yes' : 'No';
    }
    if (typeof parsed === 'object') return JSON.stringify(formatStructuredDates(parsed, key), null, 2);
    return isDateKey(key) ? formatDateValue(parsed) : String(parsed);
};
const cleanSnapshot = (snapshot) => Object.fromEntries(Object.entries(snapshot || {}).filter(([key]) => key !== 'id' && !key.endsWith('_id')));
const auditDisplayValue = (record, key) => record?.[key] !== undefined
    ? displayValue(record[key], record.field_changed)
    : displayValue(record?.[key === 'old_display_value' ? 'old_value' : 'new_value'], record.field_changed);
const arrayValue = (value) => {
    const parsed = parseValue(value);
    return Array.isArray(parsed) ? parsed : [];
};
const summary = (group) => {
    if (group.action === 'Verification Submitted') return 'Full renewal verification request submitted';
    if (group.action === 'Delete') return `${group.module} record deleted`;
    if (group.action === 'Create') return `New ${group.module.toLowerCase()} created`;
    if (group.module === 'Roles & Permissions') return 'Permissions updated';
    const fields = (group.records || []).map((record) => fieldLabel(record.field_changed));
    return `${fields.slice(0, 2).join(', ')}${fields.length > 2 ? ` +${fields.length - 2} more` : ''} changed`;
};
const changedByLabel = (group) => {
    const actor = group.changed_by_username || group.changed_by_name || group.changed_by_user_id || '-';
    return group.represented_by_username
        ? `${actor} (as ${group.represented_by_username})`
        : actor;
};

const splitDateTime = (value) => {
    const formatted = formatDateTime(value);
    if (formatted === '-') return { date: '-', time: '-' };
    const match = String(formatted).match(/^(.+?)\s+(\d{2}:\d{2}(?::\d{2})?)$/);
    return match
        ? { date: match[1], time: match[2] }
        : { date: formatted, time: '-' };
};

const MEANINGFUL_CREATE_FIELDS = {
    Customer: ['username'],
    Dealer: ['dealer_name'],
    Technician: ['technician_name'],
    User: ['employee_name', 'username', 'role_id', 'status'],
    Role: ['role_name', 'status'],
    Platform: ['platform_name', 'status'],
    'Payment Mode': ['mode_name', 'status'],
    'Device Type': ['device_type', 'status'],
    'SIM Type': ['sim_type', 'status'],
    'Support Ticket': ['ticket_id', 'issue', 'priority', 'status', 'assigned_to_user_id'],
    Device: ['imei_no', 'device_model_id', 'device_condition', 'status', 'notes'],
    SIM: ['sim_no', 'sim_type', 'status', 'notes'],
    'Stock Allocation': ['owner_type', 'owner_id', 'allocation_type', 'software', 'allocation_date', 'payment_status', 'total_amount', 'amount_paid', 'pending_amount', 'payment_mode', 'transaction_id'],
    'Stock Transfer': ['owner_type', 'owner_id', 'allocation_type'],
    'Customer Payment': ['total_sale_amount', 'total_amount', 'amount_paid', 'amount_pending', 'payment_status', 'payment_mode', 'transaction_id'],
    'Customer Vehicle Details': ['vehicle_no', 'is_relay', 'is_mines', 'vehicle_type_id', 'device_model_id', 'imei_no', 'sim_no_1', 'sim_no_2', 'validity_months'],
    'Customer Installation': ['installation_person_type', 'installation_person_id', 'lead_closure_by_type', 'lead_closure_by_user_id', 'lead_closure_by_technician_id', 'installation_date']
};

const MEANINGFUL_EDIT_FIELDS = {
    Customer: ['platform_id', 'username', 'primary_mobile_no', 'secondary_mobile_no', 'email', 'location', 'pincode', 'status'],
    Dealer: ['dealer_name', 'mobile_no', 'alternate_mobile_no', 'location', 'status'],
    Technician: ['technician_name', 'mobile_no', 'alternate_mobile_no', 'location', 'status'],
    User: ['employee_name', 'username', 'role_id', 'status'],
    Role: ['role_name', 'description', 'status'],
    Platform: ['platform_name', 'status'],
    'Payment Mode': ['mode_name', 'status'],
    'Device Type': ['device_type', 'status'],
    'SIM Type': ['sim_type', 'status'],
    Courier: ['courier_to_person', 'courier_status', 'tracking_id', 'approval_status', 'delivery_recipient_name', 'delivery_mobile_no', 'delivery_address_line1', 'delivery_address_line2', 'delivery_city', 'delivery_district', 'delivery_state', 'delivery_pincode', 'payment_status', 'payment_method', 'payment_transaction_id', 'payment_amount', 'courier_date'],
    'CRM Lead': ['lead_name', 'lead_source', 'lead_status', 'lead_stage', 'status', 'primary_mobile_no', 'location'],
    'CRM Lead Workflow': ['lead_status', 'lead_stage', 'outcome', 'closure_status', 'status'],
    'CRM Lead Follow-up': ['followup_status', 'followup_date', 'notes', 'status'],
    'CRM Lead Closure': ['closure_status', 'closure_reason', 'status'],
    'CRM Installation': ['installation_status', 'installation_date', 'technician_id', 'dealer_id', 'status'],
    'Support Ticket': ['ticket_id', 'issue', 'priority', 'status', 'assigned_to_user_id', 'resolution_notes'],
    Device: ['purchase_date', 'device_model_id', 'device_condition', 'imei_no', 'notes', 'status'],
    SIM: ['sim_no', 'sim_type', 'notes', 'status'],
    'Stock Allocation': ['owner_type', 'owner_id', 'allocation_type', 'software', 'total_amount', 'amount_paid', 'pending_amount', 'payment_status', 'payment_mode', 'transaction_id', 'notes', 'sim_status'],
    'Stock Transfer': ['owner_type', 'owner_id', 'allocation_type'],
    'Customer Payment': ['total_sale_amount', 'total_amount', 'amount_paid', 'amount_pending', 'payment_status', 'payment_mode', 'transaction_id', 'device_charge', 'software_charge', 'technician_charge', 'sim_charge', 'courier_charge'],
    'Customer Vehicle Details': ['vehicle_no', 'is_relay', 'is_mines', 'vehicle_username', 'vehicle_platform_id', 'vehicle_type_id', 'device_model_id', 'imei_no', 'sim_no_1', 'sim_no_2', 'validity_months'],
    'Customer Installation': ['installation_person_type', 'installation_person_id', 'lead_closure_by_type', 'lead_closure_by_user_id', 'lead_closure_by_technician_id', 'installation_date']
};

const isMeaningfulExportValue = (value) => {
    if (value === null || value === undefined) return false;
    const text = String(value).trim();
    if (!text || text === '-' || text.toLowerCase() === 'null') return false;
    return !/^0(?:\.0+)?$/.test(text);
};

const flattenDeleteSnapshot = (snapshot, prefix = '') => {
    if (!snapshot) return [];
    const parsed = typeof snapshot === 'string' ? parseValue(snapshot) : snapshot;
    if (!parsed || typeof parsed !== 'object') return [];
    if (Array.isArray(parsed)) {
        return parsed.flatMap((item, index) =>
            flattenDeleteSnapshot(item, prefix ? `${prefix} ${index + 1}` : `Record ${index + 1}`)
        );
    }
    return Object.entries(parsed).flatMap(([key, value]) => {
        if (key === 'id' || key.endsWith('_id') || key.startsWith('_')) return [];
        const label = prefix ? `${prefix} - ${fieldLabel(key)}` : fieldLabel(key);
        if (value && typeof value === 'object') {
            return flattenDeleteSnapshot(value, label);
        }
        if (!isMeaningfulExportValue(value)) return [];
        return [{ field: label, value: displayValue(value, key) }];
    });
};

const CUSTOMER_EXPORT_FIELDS = [
    { label: 'Vehicle No', keys: ['vehicle_no'] },
    { label: 'IMEI No', keys: ['imei_no'] },
    { label: 'SIM No', keys: ['sim_no', 'sim_no_1', 'sim_no_2'] },
    { label: 'Validity', keys: ['validity_months', 'vehicle_validity_months', 'sim_validity_months', 'current_validity_months'] },
    { label: 'Mobile No', keys: ['primary_mobile_no', 'mobile_no', 'secondary_mobile_no'] },
    { label: 'Installation Date', keys: ['installation_date', 'current_installation_date'] },
    { label: 'Installation Person', keys: ['installation_person', 'installation_person_name', 'installation_person_type'] },
    { label: 'Payment Status', keys: ['payment_status'] },
    { label: 'Lead Closure', keys: ['lead_closure', 'lead_closure_name', 'lead_closure_by_user', 'lead_closure_by_technician', 'lead_closure_by_type'] }
];

const customerSnapshotExportDetails = (snapshot) => {
    const valuesByKey = new Map(CUSTOMER_EXPORT_FIELDS.flatMap(({ keys }) => keys.map((key) => [key, []])));
    const collect = (value) => {
        if (Array.isArray(value)) {
            value.forEach(collect);
            return;
        }
        if (!value || typeof value !== 'object') return;
        Object.entries(value).forEach(([key, child]) => {
            if (valuesByKey.has(key) && (typeof child !== 'object' || child === null) && isMeaningfulExportValue(child)) {
                const values = valuesByKey.get(key);
                const formatted = displayValue(child, key);
                if (!values.includes(formatted)) values.push(formatted);
            }
            if (child && typeof child === 'object') collect(child);
        });
    };
    collect(normalizeSnapshot(snapshot));
    return CUSTOMER_EXPORT_FIELDS.flatMap(({ label, keys }) => {
        const values = [...new Set(keys.flatMap((key) => valuesByKey.get(key) || []))];
        return values.length ? [`${label}: ${values.join(', ')}`] : [];
    });
};

const customerNameFromSnapshot = (snapshot) => {
    const names = [];
    const collect = (value) => {
        if (Array.isArray(value)) {
            value.forEach(collect);
            return;
        }
        if (!value || typeof value !== 'object') return;
        Object.entries(value).forEach(([key, child]) => {
            if (['customer_name', 'customer', 'username'].includes(key)
                && (typeof child !== 'object' || child === null)
                && isMeaningfulExportValue(child)) {
                const name = displayValue(child, key);
                if (!names.includes(name)) names.push(name);
            }
            if (child && typeof child === 'object') collect(child);
        });
    };
    collect(normalizeSnapshot(snapshot));
    return names[0] || '';
};

const customerNameForGroup = (group, snapshot) => {
    if (isMeaningfulExportValue(group.customer_name)) return group.customer_name;
    const snapshotName = customerNameFromSnapshot(snapshot);
    if (snapshotName) return snapshotName;
    const customerRecord = (group.records || []).find((record) =>
        ['customer', 'customer_id', 'customer_name', 'username'].includes(record.field_changed)
    );
    const recordName = customerRecord?.new_display_value || customerRecord?.old_display_value || '';
    return isMeaningfulExportValue(recordName) ? recordName : '';
};

const findSnapshotFieldValues = (value, field, found = []) => {
    if (Array.isArray(value)) {
        value.forEach((item) => findSnapshotFieldValues(item, field, found));
    } else if (value && typeof value === 'object') {
        Object.entries(value).forEach(([key, item]) => {
            if (key === field && item !== null && item !== undefined && item !== '') {
                found.push(item);
            } else {
                findSnapshotFieldValues(item, field, found);
            }
        });
    }
    return found;
};

const customerAuditIdentity = (group, snapshot) => {
    const records = group.records || [];
    const snapshotValues = records
        .filter((record) => record.field_changed === 'record_snapshot')
        .flatMap((record) => [record.new_value, record.old_value])
        .map((value) => parseValue(value));
    if (snapshot) snapshotValues.push(snapshot);

    const fieldValue = (field) => {
        const fromSnapshot = snapshotValues
            .flatMap((value) => findSnapshotFieldValues(value, field));
        if (fromSnapshot.length) return fromSnapshot[0];
        const record = records.find((item) => item.field_changed === field);
        return record ? (record.new_value ?? record.old_value) : null;
    };
    const module = String(group.module || '').toLowerCase();
    const customerIdValue = fieldValue('customer_id')
        ?? (module === 'customer' || module === 'customer details' ? group.customer_id : null);
    const vehicleIdValue = fieldValue('vehicle_id')
        ?? (module === 'customer vehicle details' ? group.customer_id : null);
    const customerId = Number(parseValue(customerIdValue));
    const vehicleId = Number(parseValue(vehicleIdValue));

    return {
        __customerId: Number.isInteger(customerId) && customerId > 0 ? customerId : 0,
        __vehicleId: Number.isInteger(vehicleId) && vehicleId > 0 ? vehicleId : 0
    };
};

const mergeCustomerExportRows = (rows) => {
    const namesByCustomerId = new Map();
    const namesByDateAndActor = new Map();
    const namesByDate = new Map();
    rows.forEach((row) => {
        if (row.Module !== 'Customer Details' || !isMeaningfulExportValue(row.Customer)) return;
        if (row.__customerId) namesByCustomerId.set(row.__customerId, row.Customer);
        const actorKey = `${row.Date}|${row['Changed By']}`;
        if (!namesByDateAndActor.has(actorKey)) namesByDateAndActor.set(actorKey, new Set());
        namesByDateAndActor.get(actorKey).add(row.Customer);
        if (!namesByDate.has(row.Date)) namesByDate.set(row.Date, new Set());
        namesByDate.get(row.Date).add(row.Customer);
    });

    const rowsByVehicle = new Map();
    const generalRows = [];
    const otherRows = [];
    const vehicleIdentifier = (row) => {
        if (row.__vehicleId) return `id:${row.__vehicleId}`;
        const match = String(row.Changes || '').match(
            /(?:Vehicle(?: No| Number)?|IMEI(?: No)?)\s*:\s*([^\n|]+)/i
        );
        if (!match) return '';
        const value = match[1].split('->').pop().trim().replace(/^Created Record:\s*/i, '');
        return value && value !== '-' ? `value:${value.toLowerCase()}` : '';
    };
    const mergeRow = (existing, current) => {
        const actions = new Set(existing.Action.split(', '));
        actions.add(current.Action);
        existing.Action = [...actions].join(', ');
        const changedBy = new Set([existing['Changed By'], current['Changed By']].filter(Boolean));
        existing['Changed By'] = [...changedBy].join(', ');

        const times = [existing.Time, current.Time]
            .filter((time) => isMeaningfulExportValue(time))
            .sort();
        existing.Time = times.length > 1 && times[0] !== times[times.length - 1]
            ? `${times[0]} - ${times[times.length - 1]}`
            : (times[0] || '-');

        const changes = new Set(
            existing.Changes.split('\n').concat(current.Changes.split('\n'))
                .flatMap((line) => line.split(' | '))
                .map((line) => line.replace(/^Created Record:\s*/, '').trim())
                .filter(Boolean)
        );
        existing.Changes = [...changes].join('\n');
    };

    rows.forEach((row, index) => {
        let currentRow = { ...row, __order: index };
        if (row.Module === 'Customer Details' && !isMeaningfulExportValue(row.Customer)) {
            const customerName = namesByCustomerId.get(row.__customerId);
            const names = namesByDateAndActor.get(`${row.Date}|${row['Changed By']}`);
            const dateNames = namesByDate.get(row.Date);
            if (customerName) currentRow = { ...currentRow, Customer: customerName };
            else if (names?.size === 1) currentRow = { ...currentRow, Customer: [...names][0] };
            else if (dateNames?.size === 1) currentRow = { ...currentRow, Customer: [...dateNames][0] };
        }
        if (currentRow.Module !== 'Customer Details') {
            otherRows.push(currentRow);
            return;
        }

        const vehicleKey = vehicleIdentifier(currentRow);
        if (!vehicleKey) {
            generalRows.push(currentRow);
            return;
        }

        const customerKey = isMeaningfulExportValue(currentRow.Customer)
            ? String(currentRow.Customer).toLowerCase()
            : `id:${currentRow.__customerId}`;
        const key = currentRow.Action === 'Edited'
            ? `${currentRow.Date}|${customerKey}|${currentRow.Action}`
            : vehicleKey.startsWith('id:')
                ? `${currentRow.Date}|${vehicleKey}|${currentRow.Action}`
                : `${currentRow.Date}|${customerKey}|${vehicleKey}|${currentRow.Action}`;
        const existing = rowsByVehicle.get(key);
        if (existing) mergeRow(existing, currentRow);
        else rowsByVehicle.set(key, { ...currentRow });
    });

    const generalRowsByCustomer = new Map();
    rowsByVehicle.forEach((row) => {
        const customerKey = isMeaningfulExportValue(row.Customer)
            ? String(row.Customer).toLowerCase()
            : `id:${row.__customerId}`;
        const groupKey = `${row.Date}|${customerKey}|${row.Action}`;
        if (!generalRowsByCustomer.has(groupKey)) generalRowsByCustomer.set(groupKey, []);
        generalRowsByCustomer.get(groupKey).push(row);
    });
    generalRows.forEach((row) => {
        const customerKey = isMeaningfulExportValue(row.Customer)
            ? String(row.Customer).toLowerCase()
            : `id:${row.__customerId}`;
        const matchingVehicles = generalRowsByCustomer.get(
            `${row.Date}|${customerKey}|${row.Action}`
        ) || [];
        if (matchingVehicles.length) matchingVehicles.forEach((vehicleRow) => mergeRow(vehicleRow, row));
        else otherRows.push(row);
    });

    return [...otherRows, ...rowsByVehicle.values()]
        .sort((first, second) => first.__order - second.__order)
        .map(({ __customerId, __vehicleId, __order, ...row }) => row);
};

const extractCreateSummary = (group, records) => {
    const module = String(group.module || '');
    const directPriority = {
        Customer: ['username'],
        Dealer: ['dealer_name'],
        Technician: ['technician_name'],
        User: ['employee_name', 'username'],
        Role: ['role_name'],
        Platform: ['platform_name'],
        'Payment Mode': ['mode_name'],
        'Device Type': ['device_type'],
        'SIM Type': ['sim_type'],
        Device: ['imei_no'],
        SIM: ['sim_no'],
        'Support Ticket': ['ticket_id', 'issue'],
        'Stock Allocation': ['allocation_type', 'owner', 'device', 'sim', 'payment_status'],
        'Stock Transfer': ['allocation_type', 'owner_type', 'owner_id'],
        Courier: ['tracking_id', 'courier_status', 'courier_to_person'],
        'CRM Lead': ['lead_name', 'lead_name', 'lead_source']
    }[module] || [];
    for (const field of directPriority) {
        const record = records.find((item) => item.field_changed === field);
        if (record) {
            const value = auditDisplayValue(record, 'new_display_value');
            if (isMeaningfulExportValue(value)) return `${fieldLabel(field)}: ${value}`;
        }
    }
    const snapshot = records.find((item) => item.field_changed === 'record_snapshot');
    if (!snapshot) return '';
    const rawSnapshot = snapshot.new_display_snapshot || parseValue(snapshot.new_value);
    if (!rawSnapshot || typeof rawSnapshot !== 'object') return '';
    const priorities = [
        'dealer_name', 'technician_name', 'employee_name', 'username', 'role_name',
        'platform_name', 'mode_name', 'device_type', 'sim_type', 'imei_no', 'sim_no',
        'ticket_id', 'issue', 'lead_name', 'tracking_id', 'courier_status',
        'vehicle_no', 'allocation_type', 'owner', 'device', 'sim', 'payment_status'
    ];
    const found = [];
    const collect = (value) => {
        if (!value || typeof value !== 'object') return;
        for (const key of priorities) {
            if (found.length >= 3) break;
            const candidate = value[key];
            if (isMeaningfulExportValue(candidate)) found.push(`${fieldLabel(key)}: ${candidate}`);
        }
        for (const nested of Object.values(value)) {
            if (found.length >= 3) break;
            if (Array.isArray(nested)) nested.forEach(collect);
            else if (nested && typeof nested === 'object') collect(nested);
        }
    };
    collect(rawSnapshot);
    return found.join(' | ');
};

const snapshotRecord = (group, key) => (group.records || []).find((record) => record.field_changed === 'record_snapshot')?.[key] || null;
const normalizeSnapshot = (snapshot) => {
    let normalized = snapshot;
    for (let attempt = 0; attempt < 3; attempt += 1) {
        if (typeof normalized === 'string') {
            const parsed = parseValue(normalized);
            if (parsed === normalized) break;
            normalized = parsed;
            continue;
        }
        if (Array.isArray(normalized)
            && normalized.every((item) => typeof item === 'string' || typeof item === 'number')) {
            const parsed = parseValue(normalized.join(''));
            if (parsed && typeof parsed === 'object') {
                normalized = parsed;
                continue;
            }
        }
        if (normalized && typeof normalized === 'object') {
            const keys = Object.keys(normalized);
            if (keys.length > 0 && keys.every((key) => /^\d+$/.test(key))) {
                const parsed = parseValue(Object.values(normalized).join(''));
                if (parsed && typeof parsed === 'object') {
                    normalized = parsed;
                    continue;
                }
            }
        }
        break;
    }
    return normalized;
};
const snapshotSections = (snapshot) => {
    snapshot = normalizeSnapshot(snapshot);
    if (!snapshot || typeof snapshot !== 'object') return [];
    const labels = {
        customer: 'Customer Details', customers: 'Customer Details', vehicle: 'Vehicle Details', vehicles: 'Vehicle Details',
        installation: 'Installation Details', installations: 'Installation Details', payment: 'Payment Details', payments: 'Payment Details',
        payment_part_2: 'Payment Details Part 2', cash_collections: 'Cash Collections'
    };
    const hasSections = Object.keys(snapshot).some((key) => labels[key]);
    if (!hasSections) return [{ label: 'Customer Details', rows: [snapshot] }];
    return Object.entries(snapshot).map(([section, value]) => {
        const rows = Array.isArray(value)
            ? value
            : value && typeof value === 'object'
                ? [value]
                : [{ [section]: value }];
        return {
            label: labels[section] || fieldLabel(section),
            rows
        };
    });
};
const SnapshotView = ({ snapshot, title }) => {
    snapshot = normalizeSnapshot(snapshot);
    const sections = snapshotSections(snapshot);
    if (!sections.length) return null;
    return <div className="history-snapshot"><h4>{title}</h4>{sections.map((section) => <section key={section.label}><h5>{section.label}</h5>{section.rows.map((row, index) => <dl key={`${section.label}-${index}`}>{Object.entries(row || {}).filter(([key]) => key !== 'id').map(([key, value]) => <div key={key}><dt>{fieldLabel(key)}</dt><dd>{displayValue(value, key)}</dd></div>)}</dl>)}</section>)}</div>;
};
const snapshotForRecord = (group, displayKey) => {
    const record = (group.records || []).find((item) => item.field_changed === 'record_snapshot');
    if (!record) return null;
    const displaySnapshot = normalizeSnapshot(record[displayKey]);
    const displayKeys = displaySnapshot && typeof displaySnapshot === 'object'
        ? Object.keys(displaySnapshot)
        : [];
    if (displayKeys.length > 0 && displayKeys.some((key) => !/^\\d+$/.test(key))) {
        return displaySnapshot;
    }
    const rawKey = displayKey === 'old_display_snapshot' ? 'old_value' : 'new_value';
    const rawSnapshot = normalizeSnapshot(record[rawKey]);
    return rawSnapshot && typeof rawSnapshot === 'object'
        ? cleanSnapshot(rawSnapshot)
        : null;
};

const HistoryPage = () => {
    const [history, setHistory] = useState([]);
    const [modules, setModules] = useState([]);
    const [actions, setActions] = useState(DEFAULT_ACTIONS);
    const [users, setUsers] = useState([]);
    const [filters, setFilters] = useState(emptyFilters);
    const [appliedFilters, setAppliedFilters] = useState(emptyFilters);
    const [pagination, setPagination] = useState({ page: 1, page_size: 25, total: 0, total_pages: 1 });
    const [loading, setLoading] = useState(true);
    const [exporting, setExporting] = useState(false);
    const [error, setError] = useState('');
    const [selected, setSelected] = useState(null);

    const loadHistory = async (page = 1, nextFilters = appliedFilters, pageSize = pagination.page_size) => {
        setLoading(true);
        try {
            const params = new URLSearchParams({ page, page_size: pageSize });
            Object.entries(nextFilters).forEach(([key, value]) => value && params.set(key, value));
            const response = await api.get(`/history/list.php?${params.toString()}`);
            const data = response.data?.data || {};
            setHistory(data.history || []);
            setModules(data.modules || []);
            setActions(Array.from(new Set([...DEFAULT_ACTIONS, ...(data.actions || [])])).sort(
                (first, second) => first.localeCompare(second)
            ));
            setUsers(data.users || []);
            setPagination(data.pagination || { page, page_size: pageSize, total: 0, total_pages: 1 });
            setError('');
        } catch (requestError) {
            setError(requestError.response?.data?.message || 'Unable to load audit history.');
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => { loadHistory(); }, []);
    const updateFilter = (key, value) => setFilters((current) => ({ ...current, [key]: value }));
    const applyFilters = (event) => { event.preventDefault(); setAppliedFilters(filters); loadHistory(1, filters, pagination.page_size); };
    const resetFilters = () => { setFilters(emptyFilters); setAppliedFilters(emptyFilters); loadHistory(1, emptyFilters, pagination.page_size); };

    const fetchExportRows = async () => {
        const groups = [];
        let page = 1;
        let totalPages = 1;
        do {
            const params = new URLSearchParams({ page, page_size: 100 });
            Object.entries(appliedFilters).forEach(([key, value]) => value && params.set(key, value));
            const response = await api.get(`/history/list.php?${params.toString()}`);
            const data = response.data?.data || {};
            groups.push(...(data.history || []));
            totalPages = Number(data.pagination?.total_pages || 1);
            page += 1;
        } while (page <= totalPages);

        const customerModules = new Set([
            'Customer',
            'Customer Vehicle Details',
            'Customer Installation',
            'Customer Payment',
            'Customer Cash Collection',
            'Customer Details'
        ]);
        const renewalModules = new Set([
            'Renewals',
            'Renewal Follow-ups',
            'Renewal Statuses'
        ]);
        const ignoredFields = new Set([
            'record_snapshot',
            'id',
            'customer_id',
            'vehicle_id',
            'device_id',
            'sim_id',
            'sim_id_1',
            'sim_id_2',
            'payment_id',
            'user_id',
            'created_by_user_id',
            'represented_by_user_id',
            'closed_by_user_id',
            'verification_submission_id',
            'details_completed',
            'lead_closure_id'
        ]);

        const exportRows = groups.flatMap((group) => {
            const action = String(group.action || '').toLowerCase();
            const records = (group.records || []).filter((record) =>
                record.field_changed !== 'record_snapshot'
            );
            if (action === 'create') {
                const summary = extractCreateSummary(group, group.records || []);
                const snapshotRecord = (group.records || []).find(
                    (record) => record.field_changed === 'record_snapshot'
                );
                const createSnapshot = snapshotRecord?.new_display_snapshot
                    || snapshotRecord?.new_value;
                const isCustomerChange = customerModules.has(group.module);
                const identity = isCustomerChange
                    ? customerAuditIdentity(group, createSnapshot)
                    : {};
                const detailLines = isCustomerChange
                    ? customerSnapshotExportDetails(createSnapshot)
                    : [];
                if (!summary && !detailLines.length) return [];
                const { date, time } = splitDateTime(group.changed_at);
                const summaryParts = summary.split(' | ').filter((part) => {
                    const value = part.slice(part.indexOf(':') + 1).trim().toLowerCase();
                    return !value || !detailLines.some((line) =>
                        line.slice(line.indexOf(':') + 1).trim().toLowerCase() === value
                    );
                });
                const summaryLine = summaryParts.length
                    ? `Created Record: ${summaryParts.join(' | ')}`
                    : '';
                return [{
                    Date: date,
                    Time: time,
                    Customer: isCustomerChange
                        ? (customerNameForGroup(group, createSnapshot) || '-')
                        : '-',
                    Module: isCustomerChange ? 'Customer Details' : (group.module || '-'),
                    Action: 'Added',
                    Changes: [
                        summaryLine,
                        ...detailLines
                    ].filter(Boolean).join('\n'),
                    'Changed By': changedByLabel(group),
                    ...identity
                }];
            }
            if (action === 'delete') {
                const snapshotRecordRow = (group.records || []).find(
                    (record) => record.field_changed === 'record_snapshot'
                );
                const snapshot = snapshotRecordRow?.old_display_snapshot
                    || snapshotRecordRow?.old_display_value
                    || snapshotRecordRow?.old_value;
                const deletedFields = flattenDeleteSnapshot(snapshot);
                if (!deletedFields.length) {
                    deletedFields.push({
                        field: 'Record',
                        value: `${group.module || 'Record'} deleted`
                    });
                }
                const { date, time } = splitDateTime(group.changed_at);
                const isCustomerChange = customerModules.has(group.module);
                const identity = isCustomerChange
                    ? customerAuditIdentity(group, snapshot)
                    : {};
                return [{
                    Date: date,
                    Time: time,
                    Customer: isCustomerChange
                        ? (customerNameForGroup(group, snapshot) || '-')
                        : '-',
                    Module: isCustomerChange ? 'Customer Details' : (group.module || '-'),
                    Action: 'Deleted',
                    Changes: deletedFields.map((item) => `${item.field}: ${item.value} -> -`).join('\n'),
                    'Changed By': changedByLabel(group),
                    ...identity
                }];
            }
            if (action === 'verification submitted') {
                const snapshotRecordRow = (group.records || []).find(
                    (record) => record.field_changed === 'record_snapshot'
                );
                const payload = snapshotRecordRow?.new_value
                    ? parseValue(snapshotRecordRow.new_value)
                    : null;
                if (!payload || typeof payload !== 'object') return [];
                const { date, time } = splitDateTime(group.changed_at);
                return [{
                    Date: date,
                    Time: time,
                    Customer: customerNameForGroup(group, payload) || '-',
                    Module: 'Renewal Verification',
                    Action: 'Verification Submitted',
                    Changes: formatFullPayloadForExport(payload),
                    'Changed By': changedByLabel(group)
                }];
            }
            if (action === 'assign' || action === 'transfer') {
                const snapshotRecordRow = (group.records || []).find(
                    (record) => record.field_changed === 'record_snapshot'
                );
                const oldSnapshot = snapshotRecordRow?.old_display_snapshot
                    || parseValue(snapshotRecordRow?.old_value)
                    || {};
                const newSnapshot = snapshotRecordRow?.new_display_snapshot
                    || parseValue(snapshotRecordRow?.new_value)
                    || {};
                const oldAssignee = oldSnapshot.assigned_user
                    ?? oldSnapshot.assigned_user_id
                    ?? '-';
                const newAssignee = newSnapshot.assigned_user
                    ?? newSnapshot.assigned_user_id
                    ?? '-';
                const { date, time } = splitDateTime(group.changed_at);
                const identity = customerModules.has(group.module)
                    ? customerAuditIdentity(group, newSnapshot)
                    : {};
                return [{
                    Date: date,
                    Time: time,
                    Customer: group.customer_name || '-',
                    Module: group.module || '-',
                    Action: actionLabel(group.action || 'Edit'),
                    Changes: `Assigned User: ${oldAssignee} -> ${newAssignee}`,
                    'Changed By': changedByLabel(group),
                    ...identity
                }];
            }
            const allowedFields = MEANINGFUL_EDIT_FIELDS[group.module];
            const snapshotRecordRow = (group.records || []).find(
                (record) => record.field_changed === 'record_snapshot'
            );
            let snapshotDetails = snapshotRecordRow
                ? normalizeSnapshot(snapshotRecordRow.new_display_snapshot)
                    || normalizeSnapshot(snapshotRecordRow.new_value)
                    || {}
                : {};
            const snapshotDetailsKeys = snapshotDetails && typeof snapshotDetails === 'object'
                ? Object.keys(snapshotDetails)
                : [];
            if (snapshotDetailsKeys.length > 0 && snapshotDetailsKeys.every((key) => /^\d+$/.test(key))) {
                const parsed = parseValue(Object.values(snapshotDetails).join(''));
                if (parsed && typeof parsed === 'object') {
                    snapshotDetails = parsed;
                }
            }
            const snapshotChangeDetails = customerModules.has(group.module)
                ? customerSnapshotExportDetails(snapshotDetails)
                : [];
            const changes = records.flatMap((record) => {
                const field = String(record.field_changed || '');
                if (ignoredFields.has(field) || field.startsWith('_')) return [];
                if (field.endsWith('_id')
                    && ![
                        'lead_closure_by_user_id',
                        'lead_closure_by_technician_id',
                        'installation_person_id',
                        'owner_id',
                        'assigned_to_user_id',
                        'platform_id',
                        'vehicle_type_id',
                        'device_model_id',
                        'validity_id',
                        'sim_validity_id',
                        'lead_closure_id'
                    ].includes(field)) return [];
                if (allowedFields && !allowedFields.includes(field)) return [];

                const oldRaw = record.old_value === null || record.old_value === undefined
                    ? ''
                    : String(record.old_value);
                const newRaw = record.new_value === null || record.new_value === undefined
                    ? ''
                    : String(record.new_value);
                if (oldRaw === newRaw) return [];
                if (field !== 'permissions'
                    && (
                        oldRaw.trim().startsWith('{')
                        || oldRaw.trim().startsWith('[')
                        || newRaw.trim().startsWith('{')
                        || newRaw.trim().startsWith('[')
                    )) return [];

                let oldValue = auditDisplayValue(record, 'old_display_value');
                let newValue = auditDisplayValue(record, 'new_display_value');
                if (field === 'permissions') {
                    let oldItems = [];
                    let newItems = [];
                    try { oldItems = JSON.parse(oldRaw); } catch { oldItems = oldRaw ? [oldRaw] : []; }
                    try { newItems = JSON.parse(newRaw); } catch { newItems = newRaw ? [newRaw] : []; }
                    if (!Array.isArray(oldItems)) oldItems = [oldItems];
                    if (!Array.isArray(newItems)) newItems = [newItems];
                    const removed = oldItems.filter((item) => !newItems.includes(item));
                    const added = newItems.filter((item) => !oldItems.includes(item));
                    oldValue = removed.length ? removed.join(', ') : '-';
                    newValue = added.length ? added.join(', ') : '-';
                }
                if (!isMeaningfulExportValue(oldValue) && !isMeaningfulExportValue(newValue)) return [];
                if (/charge|amount|pending/i.test(field)
                    && String(oldValue).trim() === '0'
                    && String(newValue).trim() === '0') return [];
                if (['is_relay', 'is_mines', 'is_ipl'].includes(field)
                    && oldValue === newValue) return [];

                return [`${fieldLabel(field)}: ${oldValue} -> ${newValue}`];
            });
            const allChanges = [...snapshotChangeDetails, ...changes];
            if (!allChanges.length) return [];
            const { date, time } = splitDateTime(group.changed_at);
            const isCustomerChange = customerModules.has(group.module)
                || renewalModules.has(group.module);
            const customerName = isCustomerChange
                ? (customerNameForGroup(group, snapshotDetails) || '-')
                : '-';
            const identity = customerModules.has(group.module)
                ? customerAuditIdentity(group, snapshotDetails)
                : {};
            return [{
                Date: date,
                Time: time,
                Customer: customerName,
                Module: renewalModules.has(group.module)
                    ? group.module
                    : customerModules.has(group.module)
                        ? 'Customer Details'
                        : (group.module || '-'),
                Action: actionLabel(group.action || 'Edit'),
                Changes: allChanges.join('\n'),
                'Changed By': changedByLabel(group),
                ...identity
            }];
        });
        return mergeCustomerExportRows(exportRows);
    };

    const handleExport = async (fileType) => {
        try {
            setExporting(true);
            const rows = await fetchExportRows();
            if (!rows.length) {
                setError('No history changes are available to export.');
                return;
            }
            const dateRange = appliedFilters.date_from || appliedFilters.date_to
                ? `${appliedFilters.date_from || 'Start'}_${appliedFilters.date_to || 'Today'}`
                : formatDateValue(new Date());
            const filename = `History_Changes_${dateRange}`;
            const columns = [
                { header: 'Date', key: 'Date' },
                { header: 'Time', key: 'Time' },
                { header: 'Customer', key: 'Customer' },
                { header: 'Module', key: 'Module' },
                { header: 'Action', key: 'Action' },
                { header: 'Changes', key: 'Changes' },
                { header: 'Changed By', key: 'Changed By' }
            ];
            if (fileType === 'pdf') {
                exportToPDF(rows, filename, 'History Change Report', columns, {
                    orientation: 'landscape',
                    format: 'a3',
                    styles: { fontSize: 7 },
                    columnStyles: {
                        0: { cellWidth: 24 },
                        1: { cellWidth: 18 },
                        2: { cellWidth: 30 },
                        5: { cellWidth: 220 },
                        6: { cellWidth: 32 }
                    }
                });
            } else {
                exportToExcel(rows, filename, 'History Changes');
            }
        } catch (exportError) {
            setError(exportError.response?.data?.message || exportError.message || 'Unable to export history.');
        } finally {
            setExporting(false);
        }
    };

    return (
        <div className="page-container history-page">
            <div className="page-header">
                <div><h2>History</h2><p className="page-subtitle">Global application audit history</p></div>
                <div style={{ display: 'flex', gap: '8px' }}>
                    <button className="btn btn-outline" type="button" onClick={() => handleExport('xlsx')} disabled={exporting || loading}><Download size={16} /> {exporting ? 'Exporting...' : 'Export Excel'}</button>
                    <button className="btn btn-outline" type="button" onClick={() => handleExport('pdf')} disabled={exporting || loading}><Download size={16} /> Export PDF</button>
                    <button className="btn btn-outline" type="button" onClick={() => loadHistory(pagination.page, appliedFilters, pagination.page_size)} disabled={loading}><RefreshCw size={16} /> Refresh</button>
                </div>
            </div>
            {error && <div className="alert alert-danger">{error}</div>}
            <div className="card">
                <div className="table-filter-card" style={{ border: 'none', boxShadow: 'none', padding: '20px 22px 20px 22px', borderBottom: '1px solid #e2e8f0', marginBottom: '10px' }}>
                    <form className="table-filter-grid history-filter-grid" style={{ gridTemplateColumns: 'repeat(3, minmax(0, 1fr))' }} onSubmit={applyFilters}>
                        {/* SEARCH */}
                        <div className="filter-group">
                            <label className="filter-label">Search</label>
                            <div className="search-input-wrapper">
                                <Search size={16} className="search-icon" />
                                <input className="form-control filter-input has-icon table-filter-search" value={filters.search} onChange={(event) => updateFilter('search', event.target.value)} placeholder="Search history..." />
                            </div>
                        </div>

                        {/* MODULE */}
                        <div className="filter-group">
                            <label className="filter-label">Module</label>
                            <SearchableDropdown
                                options={[
                                    { value: '', label: 'All modules' },
                                    ...modules.map((module) => ({ value: module, label: module }))
                                ]}
                                value={filters.module}
                                onChange={(value) => updateFilter('module', value)}
                                placeholder="All modules"
                                aria-label="Filter by module"
                                menuClassName="history-module-menu"
                            />
                        </div>

                        {/* ACTION */}
                        <div className="filter-group">
                            <label className="filter-label">Action</label>
                            <SearchableDropdown
                                options={[
                                    { value: '', label: 'All actions' },
                                    ...actions.map((action) => ({ value: action, label: action }))
                                ]}
                                value={filters.action}
                                onChange={(value) => updateFilter('action', value)}
                                placeholder="All actions"
                                aria-label="Filter by action"
                            />
                        </div>

                        {/* DATE FROM */}
                        <div className="filter-group">
                            <label className="filter-label">From Date</label>
                            <DateInput className="form-control filter-input" value={filters.date_from} onChange={(value) => {
                                if (filters.date_to && value > filters.date_to) {
                                    setError('From Date cannot be later than To Date.');
                                    return;
                                }
                                updateFilter('date_from', value);
                            }} aria-label="Date from" />
                        </div>

                        {/* DATE TO */}
                        <div className="filter-group">
                            <label className="filter-label">To Date</label>
                            <DateInput className="form-control filter-input" value={filters.date_to} onChange={(value) => {
                                if (filters.date_from && value && value < filters.date_from) {
                                    setError('From Date cannot be later than To Date.');
                                    return;
                                }
                                updateFilter('date_to', value);
                            }} aria-label="Date to" />
                        </div>

                        {/* CHANGED BY */}
                        <div className="filter-group">
                            <label className="filter-label">Changed By</label>
                            <select
                                className="form-control filter-input"
                                value={filters.changed_by}
                                onChange={(event) => updateFilter('changed_by', event.target.value)}
                                aria-label="Filter by changed user"
                            >
                                <option value="">All Users</option>
                                {users.map((user) => (
                                    <option key={user.id} value={user.id}>
                                        {user.username}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </form>

                    {/* FILTER ACTIONS */}
                    <div className="table-filter-actions">
                        <button className="btn btn-primary table-filter-btn" type="submit" onClick={applyFilters}>
                            <Search size={16} /> Apply
                        </button>
                        <button className="btn btn-secondary table-filter-btn" type="button" onMouseDown={(event) => event.preventDefault()} onClick={resetFilters}>
                            <RotateCcw size={16} /> Reset
                        </button>
                    </div>
                </div>

                <div className="table-container history-table-wrap">
                    <table className="history-table">
                        <thead>
                            <tr>
                                <th>Date &amp; Time</th>
                                <th>Module</th>
                                <th>Action</th>
                                <th>Summary</th>
                                <th>Changed By</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan="6" className="text-center">Loading history...</td></tr>
                            ) : history.length === 0 ? (
                                <tr><td colSpan="6" className="text-center empty-state">No history records found.</td></tr>
                            ) : (
                                history.map((group) => (
                                    <tr key={group.id}>
                                        <td className="history-date">{formatDateTime(group.changed_at)}</td>
                                        <td>{group.module}</td>
                                        <td><span className={`badge badge-${String(inferredGroupAction(group)).toLowerCase()}`}>{actionLabel(inferredGroupAction(group))}</span></td>
                                        <td className="history-summary">{summary(group)}</td>
                                        <td>{changedByLabel(group)}</td>
                                        <td>
                                            <button className="icon-btn view" type="button" title="View details" aria-label="View history details" onClick={() => setSelected(group)}>
                                                <Eye size={16} />
                                            </button>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
                <Pagination currentPage={pagination.page} totalItems={pagination.total} pageSize={pagination.page_size} onPageChange={(page) => loadHistory(page)} onPageSizeChange={(size) => loadHistory(1, appliedFilters, size)} itemName="history entries" />
            </div>
            <Modal isOpen={Boolean(selected)} onClose={() => setSelected(null)} title="History Details" maxWidth="900px">
                {selected && <div className="history-details"><div className="history-detail-meta"><div><strong>Date &amp; Time</strong><span>{formatDateTime(selected.changed_at)}</span></div><div><strong>Module</strong><span>{selected.module}</span></div><div><strong>Action</strong><span className={`badge badge-${String(inferredGroupAction(selected)).toLowerCase()}`}>{actionLabel(inferredGroupAction(selected))}</span></div><div><strong>Changed By</strong><span>{changedByLabel(selected)}</span></div></div>
                    {selected.action === 'Delete' ? <SnapshotView snapshot={snapshotForRecord(selected, 'old_display_snapshot') || cleanSnapshot(parseValue(selected.records?.[0]?.old_value))} title="Deleted Record" /> : selected.action === 'Create' ? <SnapshotView snapshot={snapshotForRecord(selected, 'new_display_snapshot') || cleanSnapshot(parseValue(selected.records?.[0]?.new_value))} title="Created Record" /> : <><SnapshotView snapshot={snapshotForRecord(selected, 'old_display_snapshot')} title="Old Record" /><SnapshotView snapshot={snapshotForRecord(selected, 'new_display_snapshot')} title="New Record" /><div className="history-detail-section"><h4>Changes</h4><table className="history-detail-table"><thead><tr><th>Field</th><th>Old Value</th><th>New Value</th></tr></thead><tbody>{selected.records?.filter((record) => record.field_changed !== 'record_snapshot').map((record) => { let oldValue = auditDisplayValue(record, 'old_display_value'); let newValue = auditDisplayValue(record, 'new_display_value'); if (selected.module === 'Roles & Permissions') { const oldItems = arrayValue(record.old_display_value); const newItems = arrayValue(record.new_display_value); const added = newItems.filter((item) => !oldItems.includes(item)); const removed = oldItems.filter((item) => !newItems.includes(item)); oldValue = removed.length ? `Permissions Removed:\n${removed.join('\n')}` : '-'; newValue = added.length ? `Permissions Added:\n${added.join('\n')}` : '-'; } return <tr key={record.id}><td>{fieldLabel(record.field_changed)}</td><td><pre>{oldValue}</pre></td><td><pre>{newValue}</pre></td></tr>; })}</tbody></table></div></>}
                </div>}
            </Modal>
        </div>
    );
};

export default HistoryPage;