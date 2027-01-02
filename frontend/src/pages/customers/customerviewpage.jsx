import { useCallback, useEffect, useRef, useState } from 'react';
import { useLocation, useNavigate, useParams } from 'react-router-dom';
import {
    ArrowLeft,
    ChevronDown,
    Plus,
    UserRound,
    CarFront,
    Wrench,
    Wallet,
    Trash2,
    LockKeyhole
} from 'lucide-react';

import api from '../../services/api';
import { showGlobalError } from '../../context/ErrorContext';
import { fetchAllPaginatedRecords } from '../../utils/fetchAllPaginatedRecords';
import { useAuth } from '../../context/AuthContext';
import { usePaymentModes } from '../../constants/paymentModes';
import {
    saveCustomerDraft
} from '../../utils/customerSubmission';
import { lookupSharedPaymentTransaction } from '../../utils/customerPaymentTransactionLookup';
import {
    getCustomerFieldErrors,
    sanitizeCustomerField,
    validateCustomerForm
} from '../../utils/customerValidation';
import {
    installationTypes,
    isInstallationDetailsComplete,
    isInstallationPersonRequired,
    mergeVehicleDraft
} from '../../utils/installationValidation';
import { formatCustomerVehicleNo, isBharatAis140Model } from '../../utils/customerVehicle';
import { normalizeCurrency } from '../../utils/paymentValidation';
import DateInput from '../../components/DateInput';
import { useConfirmation } from '../../components/Modal/useConfirmation';
import { formatDate, getTodayDate } from '../../utils/date';
import './CustomerInstallments.css';

const sectionCardStyle = {
    background: '#fff',
    border: '1px solid #e5e7eb',
    borderRadius: '18px',
    padding: '20px',
    marginBottom: '20px',
    boxShadow: '0 2px 8px rgba(15, 23, 42, 0.04)'
};

const fieldStyle = {
    display: 'flex',
    flexDirection: 'column',
    gap: '6px',
    padding: '12px 14px',
    border: '1px solid #e5e7eb',
    borderRadius: '12px',
    background: '#f8fafc'
};

const inputStyle = {
    width: '100%',
    border: '1px solid #d1d5db',
    borderRadius: '10px',
    padding: '8px 10px',
    fontSize: '14px',
    background: '#fff'
};

const changedVehicleFieldCategories = {
    vehicle: new Set([
        'vehicle_no',
        'is_relay',
        'is_mines',
        'is_ipl',
        'vehicle_username',
        'vehicle_platform_id',
        'vehicle_type_id',
        'device_model_id',
        'imei_no',
        'sim_no_1',
        'sim_no_2',
        'validity_id'
    ]),
    installation: new Set([
        'vehicle_installation_type',
        'vehicle_installation_person_id',
        'vehicle_lead_closure_by_user_id',
        'vehicle_lead_closure_by_type',
        'vehicle_lead_closure_by_technician_id',
        'vehicle_installation_date'
    ]),
    paymentPart1: new Set([
        'vehicle_total_sale_amount',
        'vehicle_transaction_id',
        'vehicle_payment_mode',
        'vehicle_transaction_type',
        'vehicle_original_transaction_amount',
        'vehicle_allocation_amount'
    ]),
    paymentPart2: new Set([
        'vehicle_device_charge',
        'vehicle_software_charge',
        'vehicle_technician_charge',
        'vehicle_sim_charge',
        'vehicle_courier_charge',
        'vehicle_total_amount',
        'vehicle_amount_paid',
        'vehicle_cash_recipient_type'
    ])
};

const renderValue = (value) => {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return value;
};

const getVehicleTransactionIds = (vehicle, transactions = []) => {
    const transactionIds = [
        ...transactions.map((transaction) => transaction.transaction_id),
        vehicle.vehicle_transaction_id,
        vehicle.payment_part1?.transaction_id
    ];
    const uniqueTransactionIds = [...new Set(transactionIds
        .map((transactionId) => String(transactionId || '').trim())
        .filter(Boolean))];

    return uniqueTransactionIds.length ? uniqueTransactionIds.join(', ') : '—';
};

const renderValidity = (months) => {
    if (months === null || months === undefined || months === '') {
        return '—';
    }
    const value = String(months);
    return value.toLowerCase().includes('month') ? value : `${value} Months`;
};

const getPaymentPart2Summary = (vehicle) => {
    const chargeTotal = [
        vehicle.vehicle_device_charge,
        vehicle.vehicle_software_charge,
        vehicle.vehicle_technician_charge,
        vehicle.vehicle_sim_charge,
        vehicle.vehicle_courier_charge
    ].reduce((total, charge) => total + normalizeCurrency(charge), 0);
    const amountPaid = normalizeCurrency(vehicle.vehicle_amount_paid);

    return {
        chargeTotal,
        amountPaid,
        amountPending: Math.max(chargeTotal - amountPaid, 0),
        paymentStatus: amountPaid <= 0
            ? String(vehicle.vehicle_payment_status || '').trim() === 'Pending'
                ? 'Pending'
                : 'Not Paid'
            : amountPaid < chargeTotal
                ? 'Partially Paid'
                : 'Paid'
    };
};

const hasCompletedPaymentPart2 = (vehicle) => {
    const totalSaleAmount = Number(vehicle.vehicle_total_sale_amount) || 0;
    const { chargeTotal } = getPaymentPart2Summary(vehicle);
    const totalAmount = Number(vehicle.vehicle_total_amount) || 0;

    return totalSaleAmount > 0
        && Math.abs(chargeTotal - totalSaleAmount) <= 0.005
        && Math.abs(totalAmount - totalSaleAmount) <= 0.005;
};

const isEnabledFlag = (value) => value === true || value === 1 || value === '1' || String(value).toLowerCase() === 'true';

const getInstallationPersonMismatchMessage = (vehicle) => {
    const deviceOwner = vehicle.device_owner_type && vehicle.device_owner_id
        ? {
            type: String(vehicle.device_owner_type).toLowerCase(),
            id: Number(vehicle.device_owner_id),
            status: String(vehicle.device_owner_installation_status || '').toLowerCase()
        }
        : null;
    const simOwner = vehicle.sim_owner_type && vehicle.sim_owner_id
        ? {
            type: String(vehicle.sim_owner_type).toLowerCase(),
            id: Number(vehicle.sim_owner_id),
            status: String(vehicle.sim_owner_installation_status || '').toLowerCase()
        }
        : null;
    if (
        deviceOwner &&
        simOwner &&
        (deviceOwner.type !== simOwner.type || deviceOwner.id !== simOwner.id)
    ) {
        return '';
    }

    const owner = deviceOwner || simOwner;
    const installationType = String(vehicle.vehicle_installation_type || '').trim();
    const installationPersonId = Number(vehicle.vehicle_installation_person_id || 0);
    if (!owner || !installationType || installationType === 'Direct' || installationPersonId <= 0) {
        return '';
    }

    const expectedType = owner.type === 'technician' ? 'Technician' : 'Dealer';
    const expectedPersonType = owner.type === 'technician'
        ? 'Technician'
        : owner.status === 'offsite' ? 'Offsite Dealer' : 'Onsite Dealer';
    if (
        installationPersonId !== owner.id ||
        ![expectedType, expectedPersonType].includes(installationType)
    ) {
        return 'Installation person must match the current Device or SIM owner.';
    }
    return '';
};

const createPaymentRequestKey = () =>
    globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}`;

const createInitialPaymentEntry = (vehicle, ledger = {}) => {
    const allocation = ledger.transactionAllocation || null;
    const paymentPart1 = vehicle.payment_part1 || {};
    const transactionId = String(
        allocation?.transaction_id ||
        paymentPart1.transaction_id ||
        vehicle.vehicle_transaction_id ||
        ''
    );
    return {
        request_key: createPaymentRequestKey(),
        transaction_type: allocation
            ? 'existing'
            : transactionId
                ? (paymentPart1.transaction_type || 'legacy')
                : 'none',
        transaction_id: transactionId,
        amount: String(
            allocation?.allocated_amount ??
            paymentPart1.allocation_amount ??
            vehicle.vehicle_amount_paid ??
            ''
        ),
        payment_mode: allocation?.payment_mode || paymentPart1.payment_mode || vehicle.vehicle_payment_mode || 'Cash',
        payment_date: getTodayDate()
    };
};

const EditField = ({ label, value, onChange, type = 'text', digitsOnly = false, min, max, step, maxLength, inputMode, id, error, onBlur, disabled = false, placeholder = '' }) => (
    <div style={fieldStyle}>
        <strong>{label}</strong>
        {type === 'date' ? (
            <input
                id={id}
                type="date"
                value={value ?? ''}
                onChange={(event) => onChange(event.target.value)}
                onBlur={onBlur}
                min={min}
                max={max}
                disabled={disabled}
                style={inputStyle}
            />
        ) : (
            <input
                id={id}
                type={type}
                value={value ?? ''}
                onChange={(event) => onChange(digitsOnly ? event.target.value.replace(/\D/g, '').slice(0, 6) : event.target.value)}
                onBlur={onBlur}
                inputMode={digitsOnly ? 'numeric' : inputMode}
                maxLength={maxLength ?? (digitsOnly ? 6 : undefined)}
                pattern={digitsOnly ? '[0-9]{6}' : undefined}
                min={min}
                max={max}
                step={step}
                disabled={disabled}
                placeholder={placeholder}
                style={inputStyle}
            />
        )}
        {error && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {error}</small>}
    </div>
);

const EditSelect = ({ label, value, onChange, options, getValue, getLabel, placeholder = 'Select', id, error, onBlur, disabled = false }) => (
    <div style={fieldStyle}>
        <strong>{label}</strong>
        <select
            id={id}
            value={value ?? ''}
            onChange={(event) => onChange(event.target.value)}
            onBlur={onBlur}
            disabled={disabled}
            style={inputStyle}
        >
            <option value="">{placeholder}</option>
            {options.map((option) => (
                <option key={getValue(option)} value={getValue(option)}>
                    {getLabel(option)}
                </option>
            ))}
        </select>
        {error && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {error}</small>}
    </div>
);

const CustomerViewPage = () => {
    const PAYMENT_MODES = usePaymentModes();
    const navigate = useNavigate();
    const location = useLocation();
    const { customerId } = useParams();
    const { confirm, confirmationDialog } = useConfirmation();
    const { hasPermission } = useAuth();

    const isEditMode = location.pathname.endsWith('/edit');
    const canAddVehicle = hasPermission('customers.add');
    const canDeleteVehicle = hasPermission('customers.delete');
    const canAddPlatform = hasPermission('platforms.add');

    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const saveRequestRef = useRef(false);
    const assetValidationCustomerIdRef = useRef(customerId);
    const [error, setError] = useState('');
    const [success, setSuccess] = useState('');
    const [validationAttempted, setValidationAttempted] = useState(false);
    const [touchedFields, setTouchedFields] = useState({});
    const [assetValidationErrors, setAssetValidationErrors] = useState({});
    const [customerChanged, setCustomerChanged] = useState(false);
    const [changedVehicles, setChangedVehicles] = useState({});
    const [replacementForms, setReplacementForms] = useState({});
    const [resumedVehicleIds, setResumedVehicleIds] = useState([]);
    const [resumedSubmissionData, setResumedSubmissionData] = useState(null);
    const [resubmitReplacementSubmissionId, setResubmitReplacementSubmissionId] = useState(0);
    const [verificationDraftId, setVerificationDraftId] = useState(0);
    const [verificationRejectionReason, setVerificationRejectionReason] = useState('');
    const [verificationRejectionReasonsByVehicle, setVerificationRejectionReasonsByVehicle] = useState({});
    const [activeEditStep, setActiveEditStep] = useState(() => {
        const requestedStep = Number(new URLSearchParams(location.search).get('step'));
        return requestedStep >= 1 && requestedStep <= 5 ? requestedStep : 1;
    });
    const [savedPaymentModes, setSavedPaymentModes] = useState({});
    const [paymentLedgerByVehicle, setPaymentLedgerByVehicle] = useState({});
    const [paymentEntriesByVehicle, setPaymentEntriesByVehicle] = useState({});
    const [paymentEntryLookupsByVehicle, setPaymentEntryLookupsByVehicle] = useState({});
    const [paymentPart1LookupsByVehicle, setPaymentPart1LookupsByVehicle] = useState({});
    const [pendingInstallmentsByVehicle, setPendingInstallmentsByVehicle] = useState({});
    const [installmentForms, setInstallmentForms] = useState({});
    const [installmentSavingVehicleId, setInstallmentSavingVehicleId] = useState(null);
    const [installmentLoadErrors, setInstallmentLoadErrors] = useState({});
    const [newVehiclePlatformName, setNewVehiclePlatformName] = useState('');
    const [masterData, setMasterData] = useState({
        platforms: [],
        vehicleTypes: [],
        deviceTypes: [],
        validities: [],
        saleAmounts: [],
        technicians: [],
        dealers: [],
        closureUsers: []
    });

    const triggerError = useCallback((msg) => {
        setError(msg);
        showGlobalError(msg);
    }, []);

    const [customerData, setCustomerData] = useState({
        customer: null,
        vehicles: [],
        installation: null,
        payment_part1: null,
        payment_part2: null
    });
    const persistedVehiclesRef = useRef({});
    const [expandedVehicleId, setExpandedVehicleId] = useState(null);
    const [selectedEditVehicleId, setSelectedEditVehicleId] = useState(null);
    const isIndependentEditMode = isEditMode && verificationDraftId === 0;
    const vehicles = customerData.vehicles || [];
    const selectedEditVehicle = vehicles.find(
        (vehicle) => String(vehicle.id) === String(selectedEditVehicleId)
    );
    const getReplacementTotalAmount = (form = {}) => {
        const total = form.replacement_type === 'Both Change (Device + SIM)'
            ? Number(form.replacement_device_charge || 0) + Number(form.replacement_sim_charge || 0)
            : Number(form.replacement_total_amount || 0);
        return Math.round(total * 100) / 100;
    };
    const replacementRequiresReactivation = (vehicle) =>
        String(vehicle?.sim_status || '').trim().toLowerCase() === 'deactive';
    const updateReplacementField = (vehicleId, field, value) => {
        setReplacementForms((previous) => ({
            ...previous,
            [vehicleId]: {
                ...previous[vehicleId],
                request_key: createPaymentRequestKey(),
                [field]: value
            }
        }));
    };

    const loadCustomerDetails = useCallback(async () => {
        if (!customerId) {
            setLoading(false);
            triggerError('Customer ID is missing.');
            return false;
        }

        if (assetValidationCustomerIdRef.current !== customerId) {
            assetValidationCustomerIdRef.current = customerId;
            setAssetValidationErrors({});
            setVerificationRejectionReason('');
            setVerificationRejectionReasonsByVehicle({});
        }

        try {
            setLoading(true);
            setError('');

            const response = await api.get(
                `/customers/details.php?customer_id=${encodeURIComponent(customerId)}`
            );

            if (!response.data?.success) {
                throw new Error(
                    response.data?.message || 'Failed to load customer details.'
                );
            }

            const data = response.data?.data || {};
            const vehicles = Array.isArray(data.vehicles)
                ? data.vehicles
                : data.vehicle
                    ? [data.vehicle]
                    : [];
            const resumeKey = `customer_edit_verification_${customerId}`;
            const savedDraft = sessionStorage.getItem(resumeKey);
            let resumedSubmission = null;
            if (savedDraft) {
                try {
                    resumedSubmission = JSON.parse(savedDraft);
                } catch (draftError) {
                    console.error('Unable to read resumed customer verification draft:', draftError);
                    sessionStorage.removeItem(resumeKey);
                }
            }
            const resumedData = resumedSubmission?.submission_data;
            const resumedReplacement = resumedData?.source === 'customer_vehicle_replacement'
                ? resumedData.replacement
                : null;
            const isReplacementCorrection = Boolean(resumedReplacement);
            const resumedDataWithLinks = resumedData ? {
                ...resumedData,
                linked_customer_id: resumedSubmission?.linked_customer_id || resumedData.linked_customer_id || null,
                linked_vehicle_id: resumedSubmission?.linked_vehicle_id || resumedData.linked_vehicle_id || null,
                linked_payment_id: resumedSubmission?.linked_payment_id || resumedData.linked_payment_id || null
            } : null;
            const linkedVehicleId = Number(resumedDataWithLinks?.linked_vehicle_id || 0);
            const resumedVehicleData = Array.isArray(resumedData?.vehicles)
                ? resumedData.vehicles
                : [resumedData?.vehicle || resumedData?.step2].filter(Boolean);
            const topLevelInstallation = resumedData?.installation || resumedData?.step3 || null;
            const resumedVehicles = resumedVehicleData.map((vehicle) => {
                const vehicleId = Number(vehicle.vehicle_record_id || vehicle.id || 0);
                const installation = vehicle.installation || (
                    resumedVehicleData.length === 1 || (linkedVehicleId > 0 && vehicleId === linkedVehicleId)
                        ? topLevelInstallation
                        : null
                );
                return {
                    ...vehicle,
                    ...(installation ? { installation } : {})
                };
            });
            const resumedSubmissionId = Number(resumedSubmission?.id || 0);
            const verificationRequestVehicleIds = new Set(resumedSubmissionId > 0
                ? vehicles
                    .filter((vehicle) => Number(vehicle.verification_submission_id || 0) === resumedSubmissionId)
                    .map((vehicle) => Number(vehicle.id))
                : []);
            const appendedResumedVehicles = resumedVehicles.filter(
                (vehicle) => Boolean(vehicle.append_vehicle ?? vehicle.appendVehicle)
            );
            const isVehicleAdditionCorrection = resumedData?.source === 'customer_vehicle_addition'
                || Boolean(resumedData?.append_vehicle)
                || appendedResumedVehicles.length > 0
                || verificationRequestVehicleIds.size > 0;
            const correctionVehicles = isVehicleAdditionCorrection && appendedResumedVehicles.length > 0
                ? appendedResumedVehicles
                : resumedVehicles;
            let preferredResumeVehicleId = linkedVehicleId;
            const rawTopLevelPaymentPart2 = resumedData?.payment_part2
                || resumedData?.paymentPart2
                || resumedData?.step5
                || null;
            const topLevelPaymentPart2 = rawTopLevelPaymentPart2
                && typeof rawTopLevelPaymentPart2 === 'object'
                && !Array.isArray(rawTopLevelPaymentPart2)
                ? { ...rawTopLevelPaymentPart2 }
                : null;
            if (topLevelPaymentPart2) {
                for (const [field, camelField] of [
                    ['device_charge', 'deviceCharge'],
                    ['software_charge', 'softwareCharge'],
                    ['technician_charge', 'technicianCharge'],
                    ['sim_charge', 'simCharge'],
                    ['courier_charge', 'courierCharge'],
                    ['total_amount', 'totalAmount'],
                    ['amount_paid', 'amountPaid'],
                    ['amount_pending', 'amountPending'],
                    ['payment_status', 'paymentStatus'],
                    ['payment_mode', 'paymentMode'],
                    ['transaction_id', 'transactionId']
                ]) {
                    if (topLevelPaymentPart2[field] === undefined
                        && topLevelPaymentPart2[camelField] !== undefined) {
                        topLevelPaymentPart2[field] = topLevelPaymentPart2[camelField];
                    }
                }
                const linkedPaymentId = Number(
                    topLevelPaymentPart2.payment_id ||
                    resumedDataWithLinks?.linked_payment_id ||
                    0
                );
                let paymentTarget = linkedVehicleId > 0
                    ? correctionVehicles.find((vehicle) =>
                        Number(vehicle.vehicle_record_id || vehicle.id || 0) === linkedVehicleId
                    )
                    : null;
                if (!paymentTarget && linkedPaymentId > 0) {
                    paymentTarget = correctionVehicles.find((vehicle) =>
                        Number(vehicle.vehicle_payment_id || vehicle.payment_id || 0) === linkedPaymentId
                    );
                }
                if (!paymentTarget && correctionVehicles.length === 1) {
                    [paymentTarget] = correctionVehicles;
                }
                if (paymentTarget) {
                    preferredResumeVehicleId = Number(
                        paymentTarget.vehicle_record_id || paymentTarget.id || preferredResumeVehicleId
                    );
                    paymentTarget.payment_part2 = {
                        ...(paymentTarget.payment_part2 || {}),
                        ...topLevelPaymentPart2,
                        ...(linkedPaymentId > 0 ? { payment_id: linkedPaymentId } : {})
                    };
                    if (linkedPaymentId > 0) {
                        paymentTarget.vehicle_payment_id = linkedPaymentId;
                    }
                }
            }
            const hydratedVehicles = vehicles.map((vehicle) => {
                const savedVehicle = resumedVehicles.find(
                    (item) => Number(item.vehicle_record_id || item.id) === Number(vehicle.id)
                );
                const mergedVehicle = mergeVehicleDraft(vehicle, savedVehicle);
                return {
                    ...mergedVehicle,
                    id: vehicle.id,
                    // The persisted vehicle record is authoritative unless this is
                    // an explicitly changed vehicle correction draft.
                    is_ipl: savedVehicle?.changed?.vehicle
                        ? savedVehicle.is_ipl
                        : vehicle.is_ipl
                };
            });
            const verificationRequestVehicles = hydratedVehicles.filter(
                (vehicle) => verificationRequestVehicleIds.has(Number(vehicle.vehicle_record_id || vehicle.id))
            );
            const existingVehicleIds = new Set(vehicles.map((vehicle) => Number(vehicle.id)));
            const resumedOnlyVehicles = resumedVehicles
                .map((vehicle, index) => ({ vehicle, index }))
                .filter(({ vehicle }) => {
                    const vehicleId = Number(vehicle.vehicle_record_id || vehicle.id || 0);
                    return vehicleId <= 0 || !existingVehicleIds.has(vehicleId);
                })
                .map(({ vehicle, index }) => {
                    const vehicleId = Number(vehicle.vehicle_record_id || vehicle.id || 0);
                    const merged = mergeVehicleDraft({
                        id: vehicleId > 0 ? vehicleId : -(index + 1),
                        ...(vehicleId > 0 ? { vehicle_record_id: vehicleId } : {})
                    }, vehicle);
                    return {
                        ...merged,
                        id: vehicleId > 0 ? vehicleId : -(index + 1),
                        vehicle_record_id: vehicleId > 0 ? vehicleId : null
                    };
                });
            let allHydratedVehicles = isVehicleAdditionCorrection
                ? verificationRequestVehicles.length > 0
                    ? verificationRequestVehicles
                    : correctionVehicles
                        .map((vehicle, index) => {
                            const vehicleId = Number(vehicle.vehicle_record_id || vehicle.id || 0);
                            const targetId = vehicleId > 0 ? vehicleId : -(index + 1);
                            return hydratedVehicles.find((item) => Number(item.id) === targetId)
                                || resumedOnlyVehicles.find((item) => Number(item.id) === targetId);
                        })
                        .filter(Boolean)
                : [...hydratedVehicles, ...resumedOnlyVehicles];
            const rejectionReason = String(resumedSubmission?.rejection_reason || '');
            const isInstallationRejection = /\b(installation|technician|dealer|installer|closure)\b/i.test(rejectionReason);
            if (isInstallationRejection) {
                allHydratedVehicles = await Promise.all(allHydratedVehicles.map(async (vehicle) => {
                    const vehicleId = Number(vehicle.vehicle_record_id || (vehicle.id > 0 ? vehicle.id : 0));
                    const params = {
                        customer_id: Number(customerId),
                        vehicle_id: vehicleId
                    };
                    const ownerFields = {};
                    const lookups = [];
                    if (vehicle.imei_no) {
                        lookups.push(
                            api.get('/devices/get_by_imei.php', {
                                params: { ...params, imei: vehicle.imei_no }
                            }).then((response) => {
                                const device = response.data?.data || response.data?.device;
                                if (response.data?.success && device) {
                                    ownerFields.device_owner_type = device.owner_type;
                                    ownerFields.device_owner_id = device.owner_id;
                                    ownerFields.device_owner_installation_status = device.owner_installation_status;
                                }
                            }).catch((lookupError) => {
                                console.error(`Unable to resolve device owner for vehicle ${vehicleId}:`, lookupError);
                            })
                        );
                    }
                    if (vehicle.sim_no_1) {
                        lookups.push(
                            api.get('/sims/list.php', {
                                params: { ...params, search: vehicle.sim_no_1 }
                            }).then((response) => {
                                const sims = response.data?.data?.sims || [];
                                const sim = sims.find((item) => String(item.sim_no) === String(vehicle.sim_no_1));
                                if (sim) {
                                    ownerFields.sim_owner_type = sim.owner_type;
                                    ownerFields.sim_owner_id = sim.owner_id;
                                    ownerFields.sim_owner_installation_status = sim.owner_installation_status;
                                }
                            }).catch((lookupError) => {
                                console.error(`Unable to resolve SIM owner for vehicle ${vehicleId}:`, lookupError);
                            })
                        );
                    }
                    await Promise.all(lookups);
                    return {
                        ...vehicle,
                        ...Object.fromEntries(Object.entries(ownerFields).filter(([, value]) => value !== null && value !== undefined))
                    };
                }));
            }
            const installationMismatchVehicles = allHydratedVehicles.filter(
                (vehicle) => getInstallationPersonMismatchMessage(vehicle)
            );
            const linkedRejectionVehicle = allHydratedVehicles.find(
                (vehicle) => Number(vehicle.id) === linkedVehicleId
            );
            const rejectionVehicles = isInstallationRejection && installationMismatchVehicles.length > 0
                ? installationMismatchVehicles
                : linkedRejectionVehicle ? [linkedRejectionVehicle] : [];
            if (isInstallationRejection && installationMismatchVehicles.length > 0) {
                const linkedMismatchVehicle = installationMismatchVehicles.find(
                    (vehicle) => Number(vehicle.id) === linkedVehicleId
                );
                preferredResumeVehicleId = Number(
                    (linkedMismatchVehicle || installationMismatchVehicles[0]).id
                );
            }
            const rejectionReasonsByVehicle = Object.fromEntries(rejectionVehicles.map((vehicle) => [
                String(vehicle.id),
                rejectionReason
            ]));
            setVerificationRejectionReasonsByVehicle(rejectionReasonsByVehicle);
            persistedVehiclesRef.current = Object.fromEntries(
                vehicles.map((vehicle) => [vehicle.id, vehicle])
            );
            const paymentHistoryResults = await Promise.all(allHydratedVehicles
                .filter((vehicle) => Number(vehicle.id) > 0 && Number(vehicle.vehicle_payment_id) > 0)
                .map(async (vehicle) => {
                    try {
                        const historyResponse = await api.get(
                            '/customers/details.php',
                            {
                                params: {
                                    customer_id: Number(customerId),
                                    vehicle_id: Number(vehicle.id),
                                    payment_id: Number(vehicle.vehicle_payment_id)
                                }
                            }
                        );
                        if (!historyResponse.data?.success) {
                            throw new Error(historyResponse.data?.message || 'Failed to load payment history.');
                        }
                        const historyData = historyResponse.data.data || {};
                        return [
                            vehicle.id,
                            {
                                paymentId: Number(historyData.payment_part2?.payment_id || vehicle.vehicle_payment_id),
                                transactions: historyData.payment_transactions || [],
                                transactionAllocation: historyData.payment_part1?.transaction_allocation || null,
                                pendingInstallments: historyData.payment_installment_requests || [],
                                error: ''
                            }
                        ];
                    } catch (historyError) {
                        return [
                            vehicle.id,
                            {
                                paymentId: Number(vehicle.vehicle_payment_id),
                                transactions: [],
                                transactionAllocation: null,
                                pendingInstallments: [],
                                error: historyError.response?.data?.message || historyError.message || 'Failed to load payment history.'
                            }
                        ];
                    }
                }));
            setPaymentLedgerByVehicle(Object.fromEntries(paymentHistoryResults));
            const paymentLedgers = Object.fromEntries(paymentHistoryResults);
            setPaymentEntriesByVehicle(Object.fromEntries(allHydratedVehicles.map((vehicle) => {
                const ledger = paymentLedgers[vehicle.id] || { transactions: [] };
                return [
                    vehicle.id,
                    ledger.transactions.length > 0
                        ? []
                        : [createInitialPaymentEntry(vehicle, ledger)]
                ];
            })));
            setPendingInstallmentsByVehicle(Object.fromEntries(paymentHistoryResults.map(([vehicleId, ledger]) => [
                vehicleId,
                ledger.pendingInstallments || []
            ])));
            setInstallmentLoadErrors(Object.fromEntries(paymentHistoryResults
                .filter(([, ledger]) => ledger.error)
                .map(([vehicleId, ledger]) => [vehicleId, ledger.error])));
            setInstallmentForms(Object.fromEntries(paymentHistoryResults.map(([vehicleId]) => [
                vehicleId,
                {
                    amount: '',
                    paymentMode: '',
                    transactionId: '',
                    paymentDate: getTodayDate(),
                    notes: '',
                    requestKey: createPaymentRequestKey()
                }
            ])));
            setCustomerData({
                customer: data.customer
                    ? {
                        ...data.customer,
                        status: data.customer.status || 'Active',
                        ...(resumedData?.customer || {}),
                        vehicles: allHydratedVehicles
                    }
                    : null,
                vehicles: allHydratedVehicles,
                installation: data.installation || null,
                payment_part1: data.payment_part1 || null,
                payment_part2: data.payment_part2 || null
            });
            const linkedVehicle = allHydratedVehicles.find(
                (vehicle) => Number(vehicle.id) === preferredResumeVehicleId
            );
            setSelectedEditVehicleId((previous) => (
                linkedVehicle?.id ??
                (allHydratedVehicles.some((vehicle) => String(vehicle.id) === String(previous))
                    ? previous
                    : allHydratedVehicles[0]?.id ?? null)
            ));
            setSavedPaymentModes(Object.fromEntries(
                allHydratedVehicles.map((vehicle) => [
                    vehicle.id,
                    Boolean(String(vehicle.vehicle_payment_mode || '').trim())
                ])
            ));
            const resumedChanges = Object.fromEntries(allHydratedVehicles.map((vehicle, index) => {
                const vehicleId = Number(vehicle.vehicle_record_id || vehicle.id || 0);
                const savedVehicle = correctionVehicles.find((item) =>
                    Number(item.vehicle_record_id || item.id || 0) === vehicleId
                );
                return [
                    vehicleId || -(index + 1),
                    {
                        ...(savedVehicle?.changed || vehicle.changed || {}),
                        ...(vehicleId > 0 ? {} : { vehicle: true })
                    }
                ];
            }));
            setCustomerChanged(isReplacementCorrection ? false : Boolean(resumedData?.customer_changed));
            setChangedVehicles(isReplacementCorrection ? {} : resumedChanges);
            const resumedIds = isReplacementCorrection
                ? []
                : correctionVehicles
                    .filter((vehicle) =>
                        Object.values(vehicle.changed || {}).some(Boolean)
                    )
                    .map((vehicle) => Number(vehicle.vehicle_record_id || vehicle.id || 0))
                    .filter((vehicleId) => vehicleId > 0);
            setResumedVehicleIds(resumedIds);
            if (resumedReplacement) {
                const replacementVehicle = allHydratedVehicles.find(
                    (vehicle) => Number(vehicle.id) === Number(resumedReplacement.vehicle_id || linkedVehicleId)
                );
                if (replacementVehicle) {
                    const isBothChange = resumedReplacement.replacement_type === 'Both Change (Device + SIM)';
                    setReplacementForms({
                        [replacementVehicle.id]: {
                            replacement_type: resumedReplacement.replacement_type || '',
                            via_courier: Boolean(resumedReplacement.via_courier),
                            request_key: createPaymentRequestKey(),
                            new_imei_no: resumedReplacement.new_imei_no || '',
                            new_sim_no_1: resumedReplacement.new_sim_no_1 || '',
                            installation_person_type: resumedReplacement.installation_person_type || '',
                            installation_person_id: String(resumedReplacement.installation_person_id || ''),
                            lead_closure_by_type: resumedReplacement.lead_closure_by_type || 'ET Office',
                            lead_closure_by_user_id: String(resumedReplacement.lead_closure_by_user_id || ''),
                            lead_closure_by_technician_id: String(resumedReplacement.lead_closure_by_technician_id || ''),
                            installation_date: resumedReplacement.installation_date || '',
                            replacement_validity_id: String(resumedReplacement.validity_id || ''),
                            replacement_total_amount: resumedReplacement.replacement_total_amount ?? '',
                            replacement_device_charge: String(
                                resumedReplacement.replacement_device_charge
                                ?? (isBothChange ? resumedReplacement.replacement_total_amount ?? '0' : '')
                            ),
                            replacement_sim_charge: String(resumedReplacement.replacement_sim_charge ?? '0'),
                            replacement_amount_paid: resumedReplacement.replacement_amount_paid ?? '',
                            payment_mode: resumedReplacement.payment_mode || '',
                            transaction_id: resumedReplacement.transaction_id || '',
                            payment_date: resumedReplacement.payment_date || '',
                            notes: resumedReplacement.notes || ''
                        }
                    });
                    setActiveEditStep(2);
                }
            }
            setResumedSubmissionData(resumedDataWithLinks);
            setResubmitReplacementSubmissionId(
                isReplacementCorrection ? resumedSubmissionId : 0
            );
            setVerificationDraftId(resumedReplacement ? 0 : Number(resumedSubmission?.id || 0));
            setVerificationRejectionReason(String(resumedSubmission?.rejection_reason || ''));
            return true;
        } catch (err) {
            console.error('Customer view loading error:', err);
            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Failed to load customer details.'
            );
            return false;
        } finally {
            setLoading(false);
        }
    }, [customerId, triggerError]);

    useEffect(() => {
        loadCustomerDetails();
    }, [loadCustomerDetails]);

    useEffect(() => {
        if (!isEditMode) {
            return;
        }

        const loadMasters = async () => {
            try {
                const [
                    platforms,
                    vehicleTypes,
                    deviceTypes,
                    validities,
                    techniciansResponse,
                    dealersResponse,
                    closureUsersResponse
                ] = await Promise.all([
                    fetchAllPaginatedRecords('/platforms/list.php', 'platforms'),
                    fetchAllPaginatedRecords('/vehicle_types/list.php', 'vehicle_types'),
                    fetchAllPaginatedRecords('/device_types/list.php', 'device_types'),
                    fetchAllPaginatedRecords('/sim_validities/list.php', 'validities'),
                    api.get('/technicians/list.php'),
                    api.get('/dealers/list.php?for_installation=1'),
                    api.get('/users/list.php?scope=lead_closure_by_users')
                ]);

                const list = (response, key) => response.data?.data?.[key] || [];
                setMasterData({
                    platforms: platforms.filter((item) =>
                        item?.status === undefined ||
                        item?.status === null ||
                        item?.status === '' ||
                        String(item.status).toLowerCase() === 'active'
                    ),
                    vehicleTypes,
                    deviceTypes,
                    validities,
                    technicians: list(techniciansResponse, 'technicians'),
                    dealers: list(dealersResponse, 'dealers'),
                    closureUsers: list(closureUsersResponse, 'users')
                });
                try {
                    const saleAmounts = await fetchAllPaginatedRecords('/sale_amounts/list.php', 'sale_amounts');
                    setMasterData((previous) => ({
                        ...previous,
                        saleAmounts
                    }));
                } catch (saleAmountError) {
                    console.error('Customer edit sale amount loading error:', saleAmountError);
                    triggerError(
                        saleAmountError.response?.data?.message ||
                        saleAmountError.message ||
                        'Failed to load sale amount options.'
                    );
                }
            } catch (err) {
                console.error('Customer edit master data loading error:', err);
                triggerError(
                    err.response?.data?.message ||
                    err.message ||
                    'Failed to load customer edit options.'
                );
            }
        };

        loadMasters();
    }, [isEditMode, triggerError]);

    const updateCustomerField = (field, value) => {
        setCustomerChanged(true);
        setError('');
        setCustomerData((previous) => ({
            ...previous,
            customer: {
                ...(previous.customer || {}),
                [field]: sanitizeCustomerField(field, value)
            }
        }));
    };

    const updateVehicleField = (vehicleId, field, value) => {
        let updatedValue = value;
        if (field === 'vehicle_no') updatedValue = value.toUpperCase().replace(/^\s+/, '').slice(0, 20);
        if (field === 'vehicle_username') updatedValue = value.trim().slice(0, 100);
        if (field === 'imei_no') updatedValue = value.replace(/\D/g, '').slice(0, 15);
        if (field === 'sim_no_1' || field === 'sim_no_2') updatedValue = value.replace(/\D/g, '').slice(0, 13);
        setError('');
        if (['imei_no', 'sim_no_1', 'sim_no_2'].includes(field)) {
            setAssetValidationErrors((previous) => ({
                ...previous,
                [vehicleId]: {
                    ...previous[vehicleId],
                    [field]: ''
                }
            }));
        }
        const category = Object.entries(changedVehicleFieldCategories)
            .find(([, fields]) => fields.has(field))?.[0];
        const selectedDeviceModel = field === 'device_model_id'
            ? masterData.deviceTypes.find((item) => String(item.id) === String(updatedValue))
            : null;
        const updatedFields = {
            [field]: updatedValue,
            ...(['vehicle_total_sale_amount', 'vehicle_transaction_id', 'vehicle_payment_mode'].includes(field)
                ? { vehicle_payment_status: 'Pending' }
                : {}),
            ...(field === 'device_model_id' && !isBharatAis140Model(selectedDeviceModel?.device_type)
                ? { is_mines: false }
                : {})
        };
        if (category) {
            setChangedVehicles((previous) => ({
                ...previous,
                [vehicleId]: {
                    ...previous[vehicleId],
                    [category]: true,
                    fields: [
                        ...new Set([
                            ...(previous[vehicleId]?.fields || []),
                            field
                        ])
                    ]
                }
            }));
        }

        setCustomerData((previous) => ({
            ...previous,
            vehicles: previous.vehicles.map((vehicle) => {
                if (Number(vehicle.id) !== Number(vehicleId)) {
                    return vehicle;
                }
                const nextVehicle = { ...vehicle, ...updatedFields };
                if (field === 'is_relay' && nextVehicle.previous_is_relay === undefined) {
                    nextVehicle.previous_is_relay = Boolean(vehicle.is_relay);
                }
                if (field === 'is_mines' && nextVehicle.previous_is_mines === undefined) {
                    nextVehicle.previous_is_mines = Boolean(vehicle.is_mines);
                }
                if (field === 'is_ipl' && nextVehicle.previous_is_ipl === undefined) {
                    nextVehicle.previous_is_ipl = Boolean(vehicle.is_ipl);
                }
                return nextVehicle;
            })
        }));
    };

    const markFieldTouched = (field) => {
        setTouchedFields((previous) => ({ ...previous, [field]: true }));
    };

    const fieldPresentation = (field, validationErrors, vehicleId = null) => {
        const isCurrentVehicle = vehicleId === null ||
            String(vehicleId) === String(selectedEditVehicleId);
        return {
            id: `edit-field-${field}`,
            error: assetValidationErrors[vehicleId]?.[field]
                || (isCurrentVehicle && (validationAttempted || touchedFields[field])
                    ? validationErrors[field] || ''
                    : ''),
            onBlur: () => markFieldTouched(field)
        };
    };

    const getActiveStepErrors = (paymentHeaderVehicle = null) => {
        const customer = customerData.customer || {};
        const vehicle = selectedEditVehicle || {};
        if (activeEditStep === 1) {
            return getCustomerFieldErrors(customer, true, true);
        }
        if (activeEditStep === 2) {
            const selectedDeviceModel = masterData.deviceTypes.find(
                (deviceType) => String(deviceType.id) === String(vehicle.device_model_id)
            );
            const isPrimarySimOptional = isBharatAis140Model(
                selectedDeviceModel?.device_type || vehicle.device_model
            );
            return {
                vehicle_no: String(vehicle.vehicle_no || '').trim() ? '' : 'Vehicle No is required.',
                vehicle_username: vehicle.vehicle_username
                    && !/^[a-zA-Z0-9.@_ -]+$/.test(String(vehicle.vehicle_username))
                    ? 'Vehicle Username can contain only letters, numbers, spaces, @, dot, underscore and hyphen.'
                    : '',
                vehicle_platform_id: vehicle.vehicle_platform_id ? '' : '',
                vehicle_type_id: vehicle.vehicle_type_id ? '' : 'Please select Vehicle Type.',
                imei_no: !vehicle.imei_no
                    ? 'IMEI No is required.'
                    : !/^\d{15}$/.test(String(vehicle.imei_no))
                        ? 'IMEI No must contain exactly 15 digits.'
                        : '',
                sim_no_1: !isPrimarySimOptional && !vehicle.sim_no_1
                    ? 'SIM No 1 is required.'
                    : vehicle.sim_no_1 && !/^(?:\d{10}|\d{13})$/.test(String(vehicle.sim_no_1))
                        ? 'SIM No 1 must contain exactly 10 or 13 digits.'
                        : '',
                sim_no_2: vehicle.sim_no_2 && !/^(?:\d{10}|\d{13})$/.test(String(vehicle.sim_no_2))
                    ? 'SIM No 2 must contain exactly 10 or 13 digits.'
                    : vehicle.sim_no_2 && vehicle.sim_no_2 === vehicle.sim_no_1
                        ? 'SIM No 1 and SIM No 2 cannot be the same.'
                        : '',
                device_model_id: vehicle.device_model_id ? '' : 'Please select Device Model.',
                validity_id: vehicle.validity_id ? '' : 'Please select Validity.'
            };
        }
        if (activeEditStep === 3) {
            const type = vehicle.vehicle_installation_type || '';
            const requiresInstallationPerson = isInstallationPersonRequired(type);
            const deviceOwner = vehicle.device_owner_type && vehicle.device_owner_id
                ? { type: String(vehicle.device_owner_type).toLowerCase(), id: Number(vehicle.device_owner_id) }
                : null;
            const simOwner = vehicle.sim_owner_type && vehicle.sim_owner_id
                ? { type: String(vehicle.sim_owner_type).toLowerCase(), id: Number(vehicle.sim_owner_id) }
                : null;
            const ownerMismatch = deviceOwner && simOwner
                && (deviceOwner.type !== simOwner.type || deviceOwner.id !== simOwner.id);
            const installationPersonMismatch = getInstallationPersonMismatchMessage(vehicle);
            const date = String(vehicle.vehicle_installation_date || '');
            let dateError = date ? '' : 'Installation Date is required.';
            if (date) {
                const [year, month, day] = date.split('-').map(Number);
                const selectedDate = new Date(year, month - 1, day);
                const today = new Date();
                selectedDate.setHours(0, 0, 0, 0);
                today.setHours(0, 0, 0, 0);
                if (
                    selectedDate.getFullYear() !== year ||
                    selectedDate.getMonth() !== month - 1 ||
                    selectedDate.getDate() !== day
                ) dateError = 'Invalid Installation Date.';
                else if (selectedDate > today) dateError = 'Future dates are not allowed.';
            }
            const leadClosureByType = String(vehicle.vehicle_lead_closure_by_type || 'ET Office');
            const leadClosureError = leadClosureByType === 'Technician'
                ? (vehicle.vehicle_lead_closure_by_technician_id
                    ? ''
                    : 'Lead Closure By technician is required.')
                : (vehicle.vehicle_lead_closure_by_user_id
                    ? ''
                    : 'Lead Closure By user is required.');
            return {
                vehicle_installation_type: ownerMismatch
                    ? 'Device and SIM are allocated to different persons. Please use Stock Transfer to move them to the same person before installation.'
                    : type ? '' : 'Installation Type is required.',
                vehicle_installation_person_id: type && requiresInstallationPerson && !vehicle.vehicle_installation_person_id
                    ? `${type === 'Technician' ? 'Technician' : type} is required.`
                    : installationPersonMismatch,
                vehicle_installation_date: dateError,
                vehicle_lead_closure_by_type: ['ET Office', 'Technician'].includes(leadClosureByType)
                    ? ''
                    : 'Select ET Office or Technician for Lead Closure By.',
                vehicle_lead_closure_by_user_id: leadClosureByType === 'ET Office'
                    ? leadClosureError
                    : '',
                vehicle_lead_closure_by_technician_id: leadClosureByType === 'Technician'
                    ? leadClosureError
                    : ''
            };
        }
        if (activeEditStep === 4) {
            const amount = Number(vehicle.vehicle_total_sale_amount);
            const transactionId = String(vehicle.vehicle_transaction_id || '');
            const paymentMode = String(vehicle.vehicle_payment_mode || '');
            const transactionType = String(vehicle.vehicle_transaction_type || (transactionId ? 'legacy' : 'new'));
            const originalAmount = Number(vehicle.vehicle_original_transaction_amount || 0);
            const allocationAmount = Number(vehicle.vehicle_allocation_amount || 0);
            const existingLookup = paymentPart1LookupsByVehicle[vehicle.id]?.data;
            return {
                vehicle_total_sale_amount: !vehicle.vehicle_total_sale_amount
                    ? 'Total Sale Amount is required.'
                    : !Number.isFinite(amount) || amount <= 0
                        ? 'Invalid Total Sale Amount.'
                        : '',
                vehicle_transaction_id: transactionId && !/^\d{6}$/.test(transactionId)
                    ? 'Transaction ID must contain exactly 6 digits.'
                        : '',
                vehicle_original_transaction_amount: transactionType === 'new' && transactionId
                    ? (!Number.isFinite(originalAmount) || originalAmount <= 0
                        ? 'Original Transaction Amount must be greater than zero.'
                        : '')
                    : '',
                vehicle_allocation_amount: transactionType === 'new' && transactionId
                    ? (!Number.isFinite(allocationAmount) || allocationAmount <= 0
                        ? 'Amount allocated to this vehicle must be greater than zero.'
                        : allocationAmount > amount
                            ? 'Vehicle allocation cannot exceed Total Sale Amount.'
                            : '')
                    : transactionType === 'existing' && transactionId
                        ? (!existingLookup
                            ? 'Lookup the existing transaction before continuing.'
                            : allocationAmount <= 0
                                ? 'Amount allocated to this vehicle must be greater than zero.'
                                : allocationAmount > amount
                                    ? 'Vehicle allocation cannot exceed Total Sale Amount.'
                                    : allocationAmount > Number(existingLookup.available_balance || 0)
                                        ? 'Vehicle allocation cannot exceed the available transaction balance.'
                                        : '')
                        : '',
                vehicle_payment_mode: transactionId && !paymentMode
                        ? 'Payment Mode is required when Transaction ID is entered.'
                        : !transactionId && paymentMode && paymentMode !== 'Cash'
                            ? 'Transaction ID is required for this payment mode.'
                            : ''
            };
        }
        if (activeEditStep === 5) {
            const persistedVehicle = paymentHeaderVehicle || vehicle;
            const saleAmount = Number(persistedVehicle.vehicle_total_sale_amount) || 0;
            const chargeFields = [
                ['vehicle_device_charge', 'Device Charge'],
                ['vehicle_software_charge', 'Software Charge'],
                ['vehicle_technician_charge', 'Technician Charge'],
                ['vehicle_sim_charge', 'SIM Charge'],
                ['vehicle_courier_charge', 'Courier Charge']
            ];
            const chargeTotal = chargeFields.reduce((total, [field]) => total + normalizeCurrency(vehicle[field]), 0);
            const amountPaid = normalizeCurrency(vehicle.vehicle_amount_paid);
            const saleLabel = `₹${saleAmount.toLocaleString('en-IN')}`;
            const isPendingOnly = chargeTotal <= 0
                && amountPaid <= 0
                && !vehicle.vehicle_cash_recipient_type
                && (!vehicle.vehicle_transaction_entries || vehicle.vehicle_transaction_entries.length === 0);
            const totalMismatch = saleAmount > 0
                ? isPendingOnly
                    ? ''
                    : chargeTotal > saleAmount
                    ? `Total charges cannot exceed Total Sale Amount of ${saleLabel}.`
                    : Math.abs(chargeTotal - saleAmount) > 0.005
                        ? `Total charges must equal Total Sale Amount of ${saleLabel}.`
                        : ''
                : '';
            const errors = {
                vehicle_total_amount: saleAmount <= 0
                    ? 'Please complete Payment Details Part 1 first.'
                    : totalMismatch
            };
            Object.assign(errors, Object.fromEntries(chargeFields.map(([field, label]) => [
                field,
                saleAmount > 0 && normalizeCurrency(vehicle[field]) > saleAmount
                    ? `${label} cannot exceed Total Sale Amount of ${saleLabel}.`
                    : ''
            ])));
            errors.vehicle_amount_paid = persistedVehicle.vehicle_payment_mode
                && (vehicle.vehicle_amount_paid === '' || vehicle.vehicle_amount_paid === null || vehicle.vehicle_amount_paid === undefined)
                    ? 'Please enter Amount Paid.'
                    : amountPaid < 0
                        ? 'Amount Paid cannot be negative.'
                        : amountPaid > chargeTotal
                            ? `Amount Paid cannot exceed Total Amount of ₹${chargeTotal.toLocaleString('en-IN')}.`
                            : '';
            return errors;
        }
        return {};
    };

    const getFirstActiveStepError = (paymentHeaderVehicle = null) => {
        if (activeEditStep === 1) {
            const customer = customerData.customer || {};
            const validationError = validateCustomerForm(customer, true);
            if (validationError) {
                const fieldError = Object.entries(getCustomerFieldErrors(customer, true, true))
                    .find(([, message]) => message === validationError);
                return fieldError || ['platform_id', validationError];
            }
            return null;
        }
        const errors = getActiveStepErrors(paymentHeaderVehicle);
        return Object.entries(errors).find(([, message]) => message);
    };

    const focusInvalidField = (field) => {
        const element = document.getElementById(`edit-field-${field}`);
        element?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        element?.focus();
    };

    const validateVehicleAvailability = async (vehicle = selectedEditVehicle) => {
        if (!vehicle) return {};
        const errors = {};
        const vehicleId = encodeURIComponent(vehicle.id);
        if (vehicle.imei_no) {
            try {
                const response = await api.get(
                    `/devices/get_by_imei.php?imei=${encodeURIComponent(vehicle.imei_no)}&customer_id=${encodeURIComponent(customerId)}&vehicle_id=${vehicleId}`
                );
                const device = response.data?.data || response.data?.device || {};
                if (!response.data?.success || !device.id) {
                    errors.imei_no = response.data?.message || 'IMEI not found in device stock.';
                } else {
                    const status = String(device.status || '').toLowerCase();
                    const ownerType = String(device.owner_type || '').toLowerCase();
                    const ownerStatus = String(device.owner_installation_status || '').toLowerCase();
                    const eligibleOwner = Number(device.owner_id) > 0 && (
                        ownerType === 'technician' ||
                        (ownerType === 'dealer' && ['onsite', 'offsite'].includes(ownerStatus))
                    );
                    if (device.is_assigned_to_another_customer) {
                        errors.imei_no = 'IMEI is already assigned to another customer.';
                    } else if (status === 'used' && !device.is_assigned_to_current_customer) {
                        errors.imei_no = 'IMEI is already used and cannot be assigned again.';
                    } else if (
                        !device.is_assigned_to_current_customer &&
                        status !== 'available' &&
                        !(status === 'allocated' && eligibleOwner)
                    ) {
                        errors.imei_no = 'This IMEI is not available for allocation.';
                    } else if (device.device_model_id && String(vehicle.device_model_id) !== String(device.device_model_id)) {
                        updateVehicleField(vehicle.id, 'device_model_id', String(device.device_model_id));
                    }
                }
            } catch (requestError) {
                errors.imei_no = requestError.response?.data?.message || requestError.message || 'IMEI not found in device stock.';
            }
        }

        for (const [field, label] of [['sim_no_1', 'SIM No 1'], ['sim_no_2', 'SIM No 2']]) {
            const simNo = String(vehicle[field] || '').trim();
            if (!simNo) continue;
            try {
                const response = await api.get(
                    `/sims/list.php?search=${encodeURIComponent(simNo)}&customer_id=${encodeURIComponent(customerId)}&vehicle_id=${vehicleId}`
                );
                const sims = response.data?.data?.sims || [];
                const sim = sims.find((item) => String(item.sim_no) === simNo);
                const status = String(sim?.status || '').toLowerCase();
                if (!sim) {
                    errors[field] = `${label} does not exist in SIM Maintenance.`;
                } else if (sim.is_assigned_to_current_customer && !sim.is_assigned_to_another_customer) {
                    continue;
                } else if (status === 'used') {
                    errors[field] = 'SIM is already used and cannot be assigned again.';
                } else if (sim.is_assigned_to_another_customer) {
                    errors[field] = 'SIM is already assigned to another customer.';
                } else {
                    const ownerType = String(sim.owner_type || '').toLowerCase();
                    const ownerStatus = String(sim.owner_installation_status || '').toLowerCase();
                    const eligibleOwner = Number(sim.owner_id) > 0 && (
                        ownerType === 'technician' ||
                        (ownerType === 'dealer' && ['onsite', 'offsite'].includes(ownerStatus))
                    );
                    if (status !== 'available' && !(status === 'allocated' && eligibleOwner)) {
                        errors[field] = `${label} is not available for allocation.`;
                    }
                }
            } catch {
                errors[field] = `${label} does not exist in SIM Maintenance.`;
            }
        }
        return errors;
    };

    const updatePaymentPart2Field = (vehicleId, field, value) => {
        setChangedVehicles((previous) => ({
            ...previous,
            [vehicleId]: {
                ...previous[vehicleId],
                paymentPart2: true
            }
        }));
        setCustomerData((previous) => ({
            ...previous,
            vehicles: previous.vehicles.map((vehicle) => {
                if (Number(vehicle.id) !== Number(vehicleId)) {
                    return vehicle;
                }

                const updatedVehicle = { ...vehicle, [field]: value };
                const summary = getPaymentPart2Summary(updatedVehicle);
                return {
                    ...updatedVehicle,
                    vehicle_total_amount: summary.chargeTotal,
                    vehicle_amount_pending: summary.amountPending,
                    vehicle_payment_status: summary.paymentStatus
                };
            })
        }));
    };

    const updatePaymentEntry = (vehicleId, index, field, value) => {
        setChangedVehicles((previous) => ({
            ...previous,
            [vehicleId]: {
                ...previous[vehicleId],
                paymentPart2: true
            }
        }));
        const nextEntries = (paymentEntriesByVehicle[vehicleId] || []).map((entry, entryIndex) => (
            entryIndex === index
                ? { ...entry, [field]: value }
                : entry
        ));
        setPaymentEntriesByVehicle((previous) => ({
            ...previous,
            [vehicleId]: nextEntries
        }));
        if (field === 'transaction_id' || field === 'transaction_type') {
            setPaymentEntryLookupsByVehicle((previous) => ({
                ...previous,
                [vehicleId]: {
                    ...previous[vehicleId],
                    [nextEntries[index]?.request_key]: null
                }
            }));
        }
        const amountPaid = nextEntries.reduce(
            (total, entry) => total + normalizeCurrency(entry.amount),
            0
        );
        setCustomerData((current) => ({
            ...current,
            vehicles: current.vehicles.map((vehicle) => {
                if (Number(vehicle.id) !== Number(vehicleId)) {
                    return vehicle;
                }
                const updatedVehicle = {
                    ...vehicle,
                    vehicle_amount_paid: amountPaid
                };
                const summary = getPaymentPart2Summary(updatedVehicle);
                return {
                    ...updatedVehicle,
                    vehicle_amount_pending: summary.amountPending,
                    vehicle_payment_status: summary.paymentStatus
                };
            })
        }));
    };

    const lookupPart1ExistingTransaction = async (vehicleId) => {
        const vehicle = selectedEditVehicleId === vehicleId
            ? selectedEditVehicle
            : vehicles.find((item) => Number(item.id) === Number(vehicleId));
        const transactionId = String(vehicle?.vehicle_transaction_id || '');
        if (String(vehicle?.vehicle_transaction_type || 'new') !== 'existing'
            || !/^[0-9]{6}$/.test(transactionId)) {
            setPaymentPart1LookupsByVehicle((previous) => ({
                ...previous,
                [vehicleId]: { data: null, error: '' }
            }));
            return;
        }
        try {
            const result = await lookupSharedPaymentTransaction({
                transactionId,
                customerId: Number(customerId),
                paymentId: Number(paymentLedgerByVehicle[vehicleId]?.paymentId || 0),
                submissionId: verificationDraftId
            });
            setPaymentPart1LookupsByVehicle((previous) => ({
                ...previous,
                [vehicleId]: { data: result, error: '' }
            }));
            if (result.payment_mode) {
                setCustomerData((previous) => ({
                    ...previous,
                    vehicles: previous.vehicles.map((item) =>
                        Number(item.id) === Number(vehicleId)
                            ? { ...item, vehicle_payment_mode: result.payment_mode }
                            : item
                    )
                }));
            }
        } catch (lookupError) {
            setPaymentPart1LookupsByVehicle((previous) => ({
                ...previous,
                [vehicleId]: {
                    data: null,
                    error: lookupError.response?.data?.message || lookupError.message
                }
            }));
        }
    };

    const lookupExistingPaymentEntry = async (vehicleId, entry) => {
        const transactionId = String(entry.transaction_id || '');
        if (entry.transaction_type !== 'existing' || !/^[0-9]{6}$/.test(transactionId)) {
            return;
        }
        try {
            const result = await lookupSharedPaymentTransaction({
                transactionId,
                customerId: Number(customerId),
                paymentId: Number(paymentLedgerByVehicle[vehicleId]?.paymentId || 0),
                submissionId: verificationDraftId
            });
            setPaymentEntryLookupsByVehicle((previous) => ({
                ...previous,
                [vehicleId]: {
                    ...previous[vehicleId],
                    [entry.request_key]: { data: result, error: '' }
                }
            }));
        } catch (lookupError) {
            setPaymentEntryLookupsByVehicle((previous) => ({
                ...previous,
                [vehicleId]: {
                    ...previous[vehicleId],
                    [entry.request_key]: {
                        data: null,
                        error: lookupError.response?.data?.message || lookupError.message
                    }
                }
            }));
        }
    };

    const addPaymentEntry = (vehicleId) => {
        setChangedVehicles((previous) => ({
            ...previous,
            [vehicleId]: {
                ...previous[vehicleId],
                paymentPart2: true
            }
        }));
        setPaymentEntriesByVehicle((previous) => ({
            ...previous,
            [vehicleId]: [
                ...(previous[vehicleId] || []),
                {
                    request_key: createPaymentRequestKey(),
                    transaction_type: 'new',
                    transaction_id: '',
                    amount: '',
                    payment_mode: '',
                    payment_date: getTodayDate()
                }
            ]
        }));
    };

    const removePaymentEntry = (vehicleId, index) => {
        setChangedVehicles((previous) => ({
            ...previous,
            [vehicleId]: {
                ...previous[vehicleId],
                paymentPart2: true
            }
        }));
        const nextEntries = (paymentEntriesByVehicle[vehicleId] || []).filter(
            (_, entryIndex) => entryIndex !== index
        );
        setPaymentEntriesByVehicle((previous) => ({
            ...previous,
            [vehicleId]: nextEntries
        }));
        const amountPaid = nextEntries.reduce(
            (total, entry) => total + normalizeCurrency(entry.amount),
            0
        );
        setCustomerData((current) => ({
            ...current,
            vehicles: current.vehicles.map((vehicle) => {
                if (Number(vehicle.id) !== Number(vehicleId)) {
                    return vehicle;
                }
                const updatedVehicle = {
                    ...vehicle,
                    vehicle_amount_paid: amountPaid
                };
                const summary = getPaymentPart2Summary(updatedVehicle);
                return {
                    ...updatedVehicle,
                    vehicle_amount_pending: summary.amountPending,
                    vehicle_payment_status: summary.paymentStatus
                };
            })
        }));
    };

    const handleBack = () => {
        navigate('/customer-management/details', {
            state: location.state
        });
    };

    const handleCancelEdit = () => {
        navigate(`/customer-management/details/${customerId}/view`, {
            state: location.state
        });
    };

    const handleAddVehicle = async () => {
        if (customerData.customer?.verification_status === 'Pending') {
            const customer = customerData.customer;
            const existingCustomerId = Number(customerId);
            const customerDetails = {
                platform_id: Number(customer.platform_id || 0),
                platform_name: customer.platform_name || '',
                username: customer.username || '',
                primary_mobile_no: customer.primary_mobile_no || '',
                secondary_mobile_no: customer.secondary_mobile_no || '',
                email: customer.email || '',
                location: customer.location || '',
                pincode: customer.pincode || '',
                status: customer.status || 'Active'
            };

            try {
                setSaving(true);
                const draftId = await saveCustomerDraft(0, existingCustomerId, {
                    source: 'customer_vehicle_addition',
                    _request_key: globalThis.crypto?.randomUUID?.()
                        || `${Date.now()}-${Math.random().toString(36).slice(2)}`,
                    existing_customer_id: existingCustomerId,
                    customer_changed: false,
                    customer: customerDetails,
                    append_vehicle: true
                });
                sessionStorage.setItem(`customer_creation_${customerId}`, JSON.stringify({
                    customer_id: existingCustomerId,
                    existing_customer_id: existingCustomerId,
                    draft_id: draftId,
                    source: 'customer_vehicle_addition',
                    customer_changed: false,
                    append_vehicle: true,
                    step1: customerDetails
                }));
            } catch (error) {
                triggerError(
                    error.response?.data?.message ||
                    error.message ||
                    'Unable to start an additional vehicle verification request.'
                );
                return;
            } finally {
                setSaving(false);
            }
        }
        navigate(`/customer-management/details/vehicle/${customerId}?mode=add`);
    };

    const handleDeleteVehicle = async (vehicleId) => {
        const confirmed = await confirm({
            title: 'Delete Vehicle',
            message: 'Are you sure you want to delete this vehicle?',
            confirmLabel: 'Delete',
            confirmClassName: 'btn-danger'
        });

        if (!confirmed) {
            return;
        }

        try {
            await api.delete('/customers/vehicle_details/delete.php', {
                data: { id: Number(vehicleId) }
            });
            await loadCustomerDetails();
        } catch (err) {
            console.error('Customer vehicle delete error:', err);
            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Failed to delete vehicle details.'
            );
        }
    };

    const updateInstallmentField = (vehicleId, field, value) => {
        setInstallmentForms((previous) => ({
            ...previous,
            [vehicleId]: {
                ...(previous[vehicleId] || {}),
                [field]: value
            }
        }));
    };

    const handleRecordInstallment = async (vehicle) => {
        const vehicleId = Number(vehicle.id);
        const ledger = paymentLedgerByVehicle[vehicleId] || {};
        const form = installmentForms[vehicleId] || {};
        const amount = normalizeCurrency(form.amount);
        const transactionId = String(form.transactionId || '').trim();
        const paymentMode = String(form.paymentMode || '');
        const pending = normalizeCurrency(vehicle.vehicle_amount_pending);

        if (customerData.customer?.verification_status !== 'Approved') {
            triggerError('Installment payments can only be recorded for an approved customer.');
            return;
        }
        if (!ledger.paymentId) {
            triggerError('The customer payment record could not be found.');
            return;
        }
        if (amount <= 0) {
            triggerError('Payment amount must be greater than zero.');
            return;
        }
        if (amount > pending) {
            triggerError(`Payment amount cannot exceed the remaining balance of ₹${pending.toLocaleString('en-IN')}.`);
            return;
        }
        if (!paymentMode) {
            triggerError('Select a payment method.');
            return;
        }
        if (!form.paymentDate) {
            triggerError('Enter the payment date.');
            return;
        }
        if (paymentMode !== 'Cash' && !/^[0-9]{6}$/.test(transactionId)) {
            triggerError('Transaction ID must contain exactly 6 digits.');
            return;
        }
        if (transactionId && !/^[0-9]{6}$/.test(transactionId)) {
            triggerError('Transaction ID must contain exactly 6 digits.');
            return;
        }

        setInstallmentSavingVehicleId(vehicleId);
        setError('');
        setSuccess('');
        try {
            const response = await api.post('/customers/payments/record_installment.php', {
                customer_id: Number(customerId),
                payment_id: ledger.paymentId,
                amount,
                payment_mode: paymentMode,
                transaction_id: transactionId,
                payment_date: form.paymentDate,
                notes: String(form.notes || '').trim(),
                request_key: form.requestKey
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Failed to record customer payment.');
            }

            const result = response.data.data;
            setPendingInstallmentsByVehicle((previous) => ({
                ...previous,
                [vehicleId]: [
                    ...(previous[vehicleId] || []).filter(
                        (request) => Number(request.id) !== Number(result.submission_id)
                    ),
                    {
                        id: result.submission_id,
                        amount,
                        payment_mode: paymentMode,
                        transaction_id: transactionId || null,
                        payment_date: form.paymentDate,
                        status: result.status
                    }
                ]
            }));
            setInstallmentForms((previous) => ({
                ...previous,
                [vehicleId]: {
                    amount: '',
                    paymentMode: '',
                    transactionId: '',
                    paymentDate: getTodayDate(),
                    notes: '',
                    requestKey: createPaymentRequestKey()
                }
            }));
            setSuccess(response.data.message || 'Installment submitted for Admin verification.');
        } catch (installmentError) {
            console.error('Customer installment payment error:', installmentError);
            triggerError(
                installmentError.response?.data?.message ||
                installmentError.message ||
                'Failed to record customer payment.'
            );
        } finally {
            setInstallmentSavingVehicleId(null);
        }
    };

    const handleSave = async ({ advance = false, navigateToStep = null, submitForVerification = false } = {}) => {
        const customer = customerData.customer || {};
        const shouldValidateStep = advance ||
            (navigateToStep !== null && navigateToStep > activeEditStep) ||
            (navigateToStep === null && (activeEditStep === 5 || isIndependentEditMode));
        if (shouldValidateStep) {
            setValidationAttempted(true);
            const firstError = getFirstActiveStepError();
            if (firstError) {
                triggerError(firstError[1]);
                focusInvalidField(firstError[0]);
                return false;
            }
            if (activeEditStep === 2) {
                const validationVehicle = selectedEditVehicle;
                setSaving(true);
                const errors = await validateVehicleAvailability(validationVehicle);
                setSaving(false);
                if (validationVehicle) {
                    setAssetValidationErrors((previous) => ({
                        ...previous,
                        [validationVehicle.id]: errors
                    }));
                }
                const assetError = Object.entries(errors).find(([, message]) => message);
                if (assetError) {
                    triggerError(assetError[1]);
                    focusInvalidField(assetError[0]);
                    return false;
                }
            }
        }

        if (
            navigateToStep === 5 &&
            Number(selectedEditVehicle?.vehicle_total_sale_amount || 0) <= 0
        ) {
            triggerError('Please complete Payment Details Part 1 first.');
            return false;
        }

        if (saveRequestRef.current) return false;
        saveRequestRef.current = true;
        try {
            setSaving(true);
            setError('');
            setSuccess('');

            let createdVehiclePlatformId = 0;
            if (selectedEditVehicle?.vehicle_platform_id === '__create_new__') {
                const platformName = newVehiclePlatformName.trim();
                if (!platformName) {
                    throw new Error('Enter a new platform name.');
                }
                const platformResponse = await api.post('/platforms/create.php', {
                    platform_name: platformName,
                    status: 'Active'
                });
                if (!platformResponse.data?.success) {
                    throw new Error(platformResponse.data?.message || 'Failed to create platform.');
                }
                createdVehiclePlatformId = Number(platformResponse.data?.data?.id || 0);
                if (!createdVehiclePlatformId) {
                    throw new Error('The new platform ID was not returned.');
                }
                setMasterData((previous) => ({
                    ...previous,
                    platforms: [
                        ...previous.platforms,
                        {
                            id: createdVehiclePlatformId,
                            platform_name: platformName,
                            status: 'Active'
                        }
                    ]
                }));
            }

            const submissionVehicles = vehicles
                .filter((vehicle) =>
                    Object.values(changedVehicles[vehicle.id] || {}).some(Boolean) ||
                    resumedVehicleIds.includes(Number(vehicle.id))
                )
                .map((vehicle) => {
                    const changed = changedVehicles[vehicle.id] || {};
                    const installationValues = [
                        vehicle.vehicle_installation_type,
                        vehicle.vehicle_lead_closure_by_type === 'Technician'
                            ? vehicle.vehicle_lead_closure_by_technician_id
                            : vehicle.vehicle_lead_closure_by_user_id,
                        vehicle.vehicle_installation_date
                    ];
                    const hasInstallationData = installationValues.some((value) => value !== null && value !== undefined && value !== '');
                    const hasCompleteInstallation = isInstallationDetailsComplete({
                        installation_person_type: vehicle.vehicle_installation_type,
                        installation_person_id: vehicle.vehicle_installation_person_id,
                        lead_closure_by_type: vehicle.vehicle_lead_closure_by_type,
                        lead_closure_by_user_id: vehicle.vehicle_lead_closure_by_user_id,
                        lead_closure_by_technician_id: vehicle.vehicle_lead_closure_by_technician_id,
                        installation_date: vehicle.vehicle_installation_date
                    });
                    const isLeavingInstallationStep = activeEditStep >= 3 ||
                        (navigateToStep !== null && navigateToStep > 3);
                    if (isLeavingInstallationStep && changed.installation && hasInstallationData && !hasCompleteInstallation) {
                        throw new Error(`Complete all installation fields for ${vehicle.vehicle_no || 'the vehicle'}.`);
                    }
                    const saleAmount = Number(vehicle.vehicle_total_sale_amount || 0);
                    if ((changed.paymentPart1 || changed.paymentPart2) && saleAmount <= 0) {
                        throw new Error(`Enter a total sale amount for ${vehicle.vehicle_no || 'the vehicle'}.`);
                    }
                    const paymentEntries = paymentEntriesByVehicle[vehicle.id] || [];
                    const paymentHistory = paymentLedgerByVehicle[vehicle.id]?.transactions || [];
                    if (changed.paymentPart2 && paymentHistory.length === 0) {
                        for (const [entryIndex, entry] of paymentEntries.entries()) {
                            const amount = normalizeCurrency(entry.amount);
                            const transactionId = String(entry.transaction_id || '').trim();
                            if (amount <= 0) {
                                if (transactionId) {
                                    throw new Error(`Enter an amount for transaction entry ${entryIndex + 1} on ${vehicle.vehicle_no || 'the vehicle'}.`);
                                }
                                continue;
                            }
                            if (!entry.payment_mode || !entry.payment_date || entry.payment_date > getTodayDate()) {
                                throw new Error(`Complete the payment mode and valid date for transaction entry ${entryIndex + 1} on ${vehicle.vehicle_no || 'the vehicle'}.`);
                            }
                            if (entry.payment_mode !== 'Cash' && !/^\d{6}$/.test(transactionId)) {
                                throw new Error(`Enter a 6-digit transaction ID for entry ${entryIndex + 1} on ${vehicle.vehicle_no || 'the vehicle'}.`);
                            }
                            if (transactionId && !/^\d{6}$/.test(transactionId)) {
                                throw new Error(`Enter a valid 6-digit transaction ID for entry ${entryIndex + 1} on ${vehicle.vehicle_no || 'the vehicle'}.`);
                            }
                            const transactionLookup = paymentEntryLookupsByVehicle[vehicle.id]?.[entry.request_key]?.data;
                            if (entry.transaction_type === 'existing'
                                && transactionLookup
                                && amount > Number(transactionLookup.available_balance || 0)) {
                                throw new Error(`Transaction entry ${entryIndex + 1} exceeds its available balance of ₹${Number(transactionLookup.available_balance || 0).toLocaleString('en-IN')}.`);
                            }
                        }
                    }
                    return {
                        ...vehicle,
                        vehicle_platform_id: vehicle.id === selectedEditVehicle?.id
                            && createdVehiclePlatformId > 0
                            ? createdVehiclePlatformId
                            : vehicle.vehicle_platform_id,
                        vehicle_record_id: Number(vehicle.vehicle_record_id || (vehicle.id > 0 ? vehicle.id : 0)),
                        changed,
                        installation: changed.installation && hasCompleteInstallation ? {
                            installation_person_type: vehicle.vehicle_installation_type,
                            installation_person_id: vehicle.vehicle_installation_person_id
                                ? Number(vehicle.vehicle_installation_person_id)
                                : null,
                            lead_closure_by_type: vehicle.vehicle_lead_closure_by_type || 'ET Office',
                            lead_closure_by_user_id: (vehicle.vehicle_lead_closure_by_type || 'ET Office') === 'ET Office'
                                ? Number(vehicle.vehicle_lead_closure_by_user_id || 0) || null
                                : null,
                            lead_closure_by_technician_id: vehicle.vehicle_lead_closure_by_type === 'Technician'
                                ? Number(vehicle.vehicle_lead_closure_by_technician_id || 0) || null
                                : null,
                            installation_date: vehicle.vehicle_installation_date
                        } : vehicle.installation || null,
                        payment_part1: changed.paymentPart1 ? {
                            total_sale_amount: saleAmount,
                            transaction_id: vehicle.vehicle_transaction_id || '',
                            payment_mode: vehicle.vehicle_payment_mode || '',
                            transaction_type: vehicle.vehicle_transaction_type || (vehicle.vehicle_transaction_id ? 'legacy' : 'new'),
                            original_transaction_amount: Number(vehicle.vehicle_original_transaction_amount || 0) || null,
                            allocation_amount: Number(vehicle.vehicle_allocation_amount || 0) || null
                        } : vehicle.payment_part1 || null,
                        payment_part2: changed.paymentPart2 ? {
                            total_sale_amount: saleAmount,
                            transaction_id: vehicle.vehicle_transaction_id || '',
                            payment_mode: vehicle.vehicle_payment_mode || '',
                            device_charge: normalizeCurrency(vehicle.vehicle_device_charge),
                            software_charge: normalizeCurrency(vehicle.vehicle_software_charge),
                            technician_charge: normalizeCurrency(vehicle.vehicle_technician_charge),
                            sim_charge: normalizeCurrency(vehicle.vehicle_sim_charge),
                            courier_charge: normalizeCurrency(vehicle.vehicle_courier_charge),
                            cash_to_technician: vehicle.vehicle_cash_recipient_type === 'Technician',
                            cash_to_dealer: vehicle.vehicle_cash_recipient_type === 'Dealer',
                            cash_to_et: vehicle.vehicle_cash_recipient_type === 'ET',
                            total_amount: getPaymentPart2Summary(vehicle).chargeTotal,
                            amount_paid: normalizeCurrency(vehicle.vehicle_amount_paid),
                            transaction_entries: paymentHistory.length > 0
                                ? []
                                : paymentEntries.filter((entry) => normalizeCurrency(entry.amount) > 0),
                            amount_pending: getPaymentPart2Summary(vehicle).amountPending,
                            payment_status: (
                                normalizeCurrency(vehicle.vehicle_device_charge)
                                + normalizeCurrency(vehicle.vehicle_software_charge)
                                + normalizeCurrency(vehicle.vehicle_technician_charge)
                                + normalizeCurrency(vehicle.vehicle_sim_charge)
                                + normalizeCurrency(vehicle.vehicle_courier_charge)
                                + normalizeCurrency(vehicle.vehicle_amount_paid)
                            ) <= 0
                                ? 'Pending'
                                : (vehicle.vehicle_payment_status || 'Not Paid')
                        } : vehicle.payment_part2 || null
                    };
                });
            const linkVehicle = submissionVehicles.find((vehicle) =>
                Number(vehicle.vehicle_payment_id || vehicle.payment_id || 0) > 0
            ) || submissionVehicles[0] || vehicles.find((vehicle) =>
                Number(vehicle.vehicle_payment_id || vehicle.payment_id || 0) > 0
            ) || vehicles[0] || null;
            const linkVehicleId = Number(linkVehicle?.vehicle_record_id || linkVehicle?.id || 0);
            const submission = {
                ...(resumedSubmissionData?.source
                    ? { source: resumedSubmissionData.source }
                    : submissionVehicles.some((vehicle) => Boolean(vehicle.append_vehicle))
                        ? { source: 'customer_vehicle_addition' }
                        : isEditMode
                            ? { source: 'customer_details_edit' }
                            : {}),
                existing_customer_id: Number(customerId),
                linked_customer_id: Number(resumedSubmissionData?.linked_customer_id || 0) || null,
                linked_vehicle_id: Number(
                    resumedSubmissionData?.linked_vehicle_id ||
                    (linkVehicleId > 0 ? linkVehicleId : 0)
                ) || null,
                linked_payment_id: Number(
                    resumedSubmissionData?.linked_payment_id ||
                    linkVehicle?.vehicle_payment_id ||
                    linkVehicle?.payment_id ||
                    0
                ) || null,
                customer_changed: customerChanged,
                customer: {
                    platform_id: Number(customer.platform_id || 0),
                    platform_name: customer.platform_name || '',
                    username: String(customer.username || '').trim(),
                    primary_mobile_no: String(customer.primary_mobile_no || '').trim(),
                    secondary_mobile_no: String(customer.secondary_mobile_no || '').trim(),
                    email: String(customer.email || '').trim(),
                    location: String(customer.location || '').trim(),
                    pincode: String(customer.pincode || '').trim(),
                    status: customer.status || 'Active'
                },
                vehicles: submissionVehicles
            };
            const verificationPayment = submissionVehicles.find((vehicle) =>
                vehicle.changed?.paymentPart2 && vehicle.payment_part2
            )?.payment_part2 ||
                resumedSubmissionData?.payment_part2 ||
                resumedSubmissionData?.vehicle?.payment_part2 ||
                resumedSubmissionData?.step5 ||
                null;
            if (verificationPayment) {
                submission.payment_part2 = verificationPayment;
            }
            submission.payment_part1 = submissionVehicles.find((vehicle) =>
                vehicle.payment_part1
            )?.payment_part1 ||
                resumedSubmissionData?.payment_part1 ||
                resumedSubmissionData?.vehicle?.payment_part1 ||
                resumedSubmissionData?.step4 ||
                null;

            let savedDraftId = verificationDraftId;
            if (customerChanged || submissionVehicles.length > 0 || verificationDraftId > 0) {
                savedDraftId = await saveCustomerDraft(
                    verificationDraftId,
                    Number(customerId),
                    submission
                );
                setVerificationDraftId(savedDraftId);
            }

            let submittedForVerification = false;
            const selectedVehicleForPending = selectedEditVehicle || submissionVehicles[0] || null;
            const paymentIsPending = activeEditStep === 4
                ? !String(selectedVehicleForPending?.vehicle_payment_mode || '').trim()
                    || String(selectedVehicleForPending?.vehicle_payment_status || '').trim() === 'Pending'
                : activeEditStep === 5
                    ? getPaymentPart2Summary(selectedVehicleForPending || {}).paymentStatus === 'Pending'
                        || getPaymentPart2Summary(selectedVehicleForPending || {}).paymentStatus === 'Not Paid'
                            && normalizeCurrency(selectedVehicleForPending?.vehicle_device_charge)
                                + normalizeCurrency(selectedVehicleForPending?.vehicle_software_charge)
                                + normalizeCurrency(selectedVehicleForPending?.vehicle_technician_charge)
                                + normalizeCurrency(selectedVehicleForPending?.vehicle_sim_charge)
                                + normalizeCurrency(selectedVehicleForPending?.vehicle_courier_charge)
                                === 0
                    : false;
            if (submitForVerification
                && !advance
                && navigateToStep === null
                && savedDraftId > 0
                && !paymentIsPending) {
                const response = await api.post('/customers/verification/submit.php', {
                    submission_id: savedDraftId,
                    submission_data: submission
                });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Failed to submit for Admin verification.');
                }
                sessionStorage.removeItem(`customer_edit_verification_${customerId}`);
                await loadCustomerDetails();
                setVerificationDraftId(0);
                setSuccess('Customer changes submitted successfully for Admin verification.');
                submittedForVerification = true;
            } else if (submitForVerification && paymentIsPending && savedDraftId > 0) {
                setVerificationDraftId(savedDraftId);
                setSuccess('Payment details saved as Pending. Complete Payment Part 2 before verification.');
            } else if (!advance && navigateToStep === null && savedDraftId === 0) {
                setCustomerChanged(false);
                setChangedVehicles({});
            }

            if (advance && activeEditStep < 5) {
                setSuccess(savedDraftId > 0 ? 'Changes saved as a draft.' : 'No changes to save.');
                setActiveEditStep((step) => step + 1);
                setValidationAttempted(false);
                setTouchedFields({});
            } else if (navigateToStep !== null) {
                setSuccess(savedDraftId > 0 ? 'Changes saved as a draft.' : '');
                setActiveEditStep(navigateToStep);
                setValidationAttempted(false);
                setTouchedFields({});
            } else {
                if (!verificationPayment && !submittedForVerification && !paymentIsPending) {
                    setSuccess('Customer details updated successfully.');
                    setTimeout(() => {
                        navigate(`/customer-management/details/${customerId}/view`, {
                            state: location.state
                        });
                    }, 250);
                }
            }
            return true;
        } catch (err) {
            console.error('Customer update error:', err);
            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Failed to update customer details.'
            );
            return false;
        } finally {
            saveRequestRef.current = false;
            setSaving(false);
        }
    };

    const saveIndependentEditSection = async () => {
        const vehicle = selectedEditVehicle;
        const vehicleId = Number(vehicle?.vehicle_record_id || vehicle?.id || 0);
        const replacementForm = replacementForms[vehicle?.id] || {};
        const isReplacementSave = activeEditStep === 2 && Boolean(replacementForm.replacement_type);
        const changeKeyByStep = {
            2: 'vehicle',
            3: 'installation',
            4: 'paymentPart1',
            5: 'paymentPart2'
        };

        const changeKey = changeKeyByStep[activeEditStep];
        const hasChanges = activeEditStep === 1
            ? customerChanged
            : Boolean(changedVehicles[vehicle?.id]?.[changeKey]) || isReplacementSave;
        const requiresReactivation = isReplacementSave && replacementRequiresReactivation(vehicle);
        const replacementTotalAmount = getReplacementTotalAmount(replacementForm);

        setError('');
        setSuccess('');
        if (!hasChanges) {
            setSuccess('No changes to save.');
            return true;
        }

        const hasPendingEdits = Object.values(changedVehicles)
            .some((changes) => Object.values(changes).some(Boolean));
        if (isReplacementSave && (customerChanged || hasPendingEdits)) {
            triggerError('Save or discard the other pending edits before starting a replacement.');
            return false;
        }

        if (isReplacementSave) {
            const replacementType = replacementForm.replacement_type;
            const changesDevice = ['Device Change', 'Both Change (Device + SIM)'].includes(replacementType);
            const changesSim = ['SIM Change', 'Both Change (Device + SIM)'].includes(replacementType);
            const newImeiNo = String(replacementForm.new_imei_no || '').trim();
            const newSimNo1 = String(replacementForm.new_sim_no_1 || '').trim();
            const isBothChange = replacementType === 'Both Change (Device + SIM)';
            const replacementDeviceCharge = Number(replacementForm.replacement_device_charge || 0);
            const replacementSimCharge = Number(replacementForm.replacement_sim_charge || 0);
            const amountPaid = Number(replacementForm.replacement_amount_paid || 0);
            const installationDate = String(replacementForm.installation_date || '');
            const paymentDate = String(replacementForm.payment_date || '');
            const today = getTodayDate();

            if (changesDevice && !/^\d{15}$/.test(newImeiNo)) {
                triggerError('Enter the new device 15-digit IMEI No.');
                return false;
            }
            if (changesSim && !/^(\d{10}|\d{13})$/.test(newSimNo1)) {
                triggerError('New SIM No 1 must contain exactly 10 or 13 digits.');
                return false;
            }
            if (requiresReactivation) {
                const leadClosureByType = replacementForm.lead_closure_by_type || 'ET Office';
                if (!replacementForm.installation_person_type
                    || (replacementForm.installation_person_type !== 'Direct' && !replacementForm.installation_person_id)
                    || (leadClosureByType === 'ET Office' && !replacementForm.lead_closure_by_user_id)
                    || (leadClosureByType === 'Technician' && !replacementForm.lead_closure_by_technician_id)
                    || !installationDate
                    || installationDate > today
                    || !replacementForm.replacement_validity_id) {
                    triggerError('For a Deactive SIM, complete the new installation details, installation date and validity.');
                    return false;
                }
            }
            if (!Number.isFinite(replacementTotalAmount) || !Number.isFinite(amountPaid) || replacementTotalAmount < 0 || amountPaid < 0 || amountPaid > replacementTotalAmount) {
                triggerError('Enter valid replacement payment amounts. Amount Paid cannot exceed the Replacement Total Amount.');
                return false;
            }
            if (isBothChange && (
                !Number.isFinite(replacementDeviceCharge)
                || !Number.isFinite(replacementSimCharge)
                || replacementDeviceCharge < 0
                || replacementSimCharge < 0
            )) {
                triggerError('Enter valid non-negative Device and SIM replacement charges.');
                return false;
            }
            if (amountPaid > 0 && !replacementForm.payment_mode) {
                triggerError('Select a Payment Mode when recording a replacement payment.');
                return false;
            }
            const replacementTransactionId = String(replacementForm.transaction_id || '');
            if (replacementTransactionId && !/^\d{6}$/.test(replacementTransactionId)) {
                triggerError('Transaction ID must contain exactly 6 digits.');
                return false;
            }
            if (amountPaid > 0 && replacementForm.payment_mode !== 'Cash' && !replacementTransactionId) {
                triggerError('Transaction ID must contain exactly 6 digits for the selected Payment Mode.');
                return false;
            }
            if (amountPaid > 0 && (!paymentDate || paymentDate > today)) {
                triggerError('Enter a valid Payment Date that is not in the future.');
                return false;
            }
        }

        setValidationAttempted(true);
        const paymentHeaderVehicle = activeEditStep === 5
            ? persistedVehiclesRef.current[vehicle?.id] || vehicle
            : null;
        const firstError = getFirstActiveStepError(paymentHeaderVehicle);
        if (firstError) {
            triggerError(firstError[1]);
            focusInvalidField(firstError[0]);
            return false;
        }

        setSaving(true);
        try {
            let response;
            if (isReplacementSave) {
                response = await api.post('/customers/replacements/create.php', {
                    action: 'submit',
                    vehicle_id: vehicleId,
                    resubmit_submission_id: resubmitReplacementSubmissionId,
                    request_key: replacementForm.request_key || createPaymentRequestKey(),
                    replacement_type: replacementForm.replacement_type,
                    via_courier: Boolean(replacementForm.via_courier),
                    new_imei_no: String(replacementForm.new_imei_no || '').trim(),
                    new_sim_no_1: String(replacementForm.new_sim_no_1 || '').trim(),
                    installation_person_type: requiresReactivation ? replacementForm.installation_person_type : '',
                    installation_person_id: requiresReactivation ? Number(replacementForm.installation_person_id || 0) : 0,
                    lead_closure_by_type: requiresReactivation
                        ? (replacementForm.lead_closure_by_type || 'ET Office')
                        : 'ET Office',
                    lead_closure_by_user_id: requiresReactivation ? Number(replacementForm.lead_closure_by_user_id || 0) : 0,
                    lead_closure_by_technician_id: requiresReactivation
                        ? Number(replacementForm.lead_closure_by_technician_id || 0)
                        : 0,
                    installation_date: requiresReactivation ? replacementForm.installation_date : '',
                    validity_id: requiresReactivation ? Number(replacementForm.replacement_validity_id || 0) : 0,
                    replacement_total_amount: replacementTotalAmount,
                    replacement_device_charge: replacementForm.replacement_device_charge ?? '',
                    replacement_sim_charge: replacementForm.replacement_sim_charge ?? '',
                    replacement_amount_paid: Number(replacementForm.replacement_amount_paid || 0),
                    payment_mode: replacementForm.payment_mode || '',
                    transaction_id: replacementForm.transaction_id || '',
                    payment_date: replacementForm.payment_date || '',
                    notes: replacementForm.notes || ''
                });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Failed to save vehicle replacement.');
                }
                sessionStorage.removeItem(`customer_edit_verification_${customerId}`);
                setResumedSubmissionData(null);
                setResubmitReplacementSubmissionId(0);
                setVerificationRejectionReason('');
                if (!(await loadCustomerDetails())) {
                    return false;
                }
                setReplacementForms((previous) => {
                    const next = { ...previous };
                    delete next[vehicle.id];
                    return next;
                });
                setValidationAttempted(false);
                setTouchedFields({});
                setSuccess(response.data.message || 'Vehicle replacement saved successfully.');
                return true;
            }

            if (activeEditStep === 2) {
                const validationVehicle = selectedEditVehicle;
                const errors = await validateVehicleAvailability(validationVehicle);
                if (validationVehicle) {
                    setAssetValidationErrors((previous) => ({
                        ...previous,
                        [validationVehicle.id]: errors
                    }));
                }
                const assetError = Object.entries(errors).find(([, message]) => message);
                if (assetError) {
                    triggerError(assetError[1]);
                    focusInvalidField(assetError[0]);
                    return false;
                }
            }

            if (activeEditStep === 1) {
                const customer = customerData.customer || {};
                response = await api.put('/customers/update.php', {
                    id: Number(customerId),
                    platform_id: Number(customer.platform_id || 0),
                    username: String(customer.username || '').trim(),
                    primary_mobile_no: String(customer.primary_mobile_no || '').trim(),
                    secondary_mobile_no: String(customer.secondary_mobile_no || '').trim(),
                    email: String(customer.email || '').trim(),
                    location: String(customer.location || '').trim(),
                    pincode: String(customer.pincode || '').trim(),
                    status: customer.status || 'Active'
                });
            } else {
                if (vehicleId <= 0) {
                    throw new Error('A saved vehicle is required to save this section.');
                }

                if (activeEditStep === 2) {
                    response = await api.put('/customers/vehicle_details/update.php', {
                        id: vehicleId,
                        customer_id: Number(customerId),
                        vehicle_no: vehicle.vehicle_no,
                        is_relay: Boolean(vehicle.is_relay),
                        is_mines: Boolean(vehicle.is_mines),
                        is_ipl: isEnabledFlag(vehicle.is_ipl),
                        vehicle_username: String(vehicle.vehicle_username || '').trim(),
                        vehicle_platform_id: Number(vehicle.vehicle_platform_id || 0) || null,
                        vehicle_type_id: Number(vehicle.vehicle_type_id),
                        imei_no: vehicle.imei_no,
                        sim_no_1: vehicle.sim_no_1,
                        sim_no_2: vehicle.sim_no_2 || null,
                        device_model_id: Number(vehicle.device_model_id),
                        validity_id: Number(vehicle.validity_id || vehicle.validity_months)
                    });
                } else if (activeEditStep === 3) {
                    response = await api.post('/customers/installations/create.php', {
                        customer_id: Number(customerId),
                        vehicle_id: vehicleId,
                        installation_person_type: vehicle.vehicle_installation_type,
                        installation_person_id: vehicle.vehicle_installation_person_id
                            ? Number(vehicle.vehicle_installation_person_id)
                            : null,
                        lead_closure_by_type: vehicle.vehicle_lead_closure_by_type || 'ET Office',
                        lead_closure_by_user_id: (vehicle.vehicle_lead_closure_by_type || 'ET Office') === 'ET Office'
                            ? Number(vehicle.vehicle_lead_closure_by_user_id || 0) || null
                            : null,
                        lead_closure_by_technician_id: vehicle.vehicle_lead_closure_by_type === 'Technician'
                            ? Number(vehicle.vehicle_lead_closure_by_technician_id || 0) || null
                            : null,
                        installation_date: vehicle.vehicle_installation_date
                    });
                } else if (activeEditStep === 4) {
                    response = await api.post('/customers/payments/create.php', {
                        customer_id: Number(customerId),
                        vehicle_id: vehicleId,
                        payment_step: 1,
                        total_sale_amount: Number(vehicle.vehicle_total_sale_amount),
                        transaction_id: vehicle.vehicle_transaction_id || '',
                        payment_mode: vehicle.vehicle_payment_mode || '',
                        transaction_type: vehicle.vehicle_transaction_type || (vehicle.vehicle_transaction_id ? 'legacy' : 'new'),
                        original_transaction_amount: Number(vehicle.vehicle_original_transaction_amount || 0) || null,
                        allocation_amount: Number(vehicle.vehicle_allocation_amount || 0) || null,
                        payment_status: 'Pending'
                    });
                } else {
                    const persistedVehicle = persistedVehiclesRef.current[vehicle.id] || vehicle;
                    const summary = getPaymentPart2Summary(vehicle);
                    response = await api.post('/customers/payments/create.php', {
                        customer_id: Number(customerId),
                        vehicle_id: vehicleId,
                        payment_step: 2,
                        total_sale_amount: Number(persistedVehicle.vehicle_total_sale_amount),
                        transaction_id: persistedVehicle.vehicle_transaction_id || '',
                        payment_mode: persistedVehicle.vehicle_payment_mode || '',
                        device_charge: normalizeCurrency(vehicle.vehicle_device_charge),
                        software_charge: normalizeCurrency(vehicle.vehicle_software_charge),
                        technician_charge: normalizeCurrency(vehicle.vehicle_technician_charge),
                        sim_charge: normalizeCurrency(vehicle.vehicle_sim_charge),
                        courier_charge: normalizeCurrency(vehicle.vehicle_courier_charge),
                        cash_to_technician: vehicle.vehicle_cash_recipient_type === 'Technician',
                        cash_to_dealer: vehicle.vehicle_cash_recipient_type === 'Dealer',
                        cash_to_et: vehicle.vehicle_cash_recipient_type === 'ET',
                        total_amount: summary.chargeTotal,
                        amount_paid: normalizeCurrency(vehicle.vehicle_amount_paid),
                        amount_pending: summary.amountPending,
                        payment_status: summary.paymentStatus
                    });
                }
            }

            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Failed to save customer details.');
            }

            if (activeEditStep === 1) {
                setCustomerChanged(false);
            } else {
                setChangedVehicles((previous) => ({
                    ...previous,
                    [vehicle.id]: {
                        ...previous[vehicle.id],
                        [changeKey]: false
                    }
                }));

                const persistedVehicle = persistedVehiclesRef.current[vehicle.id] || vehicle;
                if (activeEditStep === 2) {
                    persistedVehiclesRef.current[vehicle.id] = {
                        ...persistedVehicle,
                        vehicle_no: vehicle.vehicle_no,
                        is_relay: Boolean(vehicle.is_relay),
                        is_mines: Boolean(vehicle.is_mines),
                        is_ipl: isEnabledFlag(vehicle.is_ipl),
                        vehicle_type_id: vehicle.vehicle_type_id,
                        imei_no: vehicle.imei_no,
                        sim_no_1: vehicle.sim_no_1,
                        sim_no_2: vehicle.sim_no_2,
                        device_model_id: vehicle.device_model_id,
                        validity_id: vehicle.validity_id,
                        validity_months: vehicle.validity_months
                    };
                } else if (activeEditStep === 3) {
                    persistedVehiclesRef.current[vehicle.id] = {
                        ...persistedVehicle,
                        vehicle_installation_type: vehicle.vehicle_installation_type,
                        vehicle_installation_person_id: vehicle.vehicle_installation_person_id,
                        vehicle_lead_closure_by_type: vehicle.vehicle_lead_closure_by_type || 'ET Office',
                        vehicle_lead_closure_by_user_id: vehicle.vehicle_lead_closure_by_user_id,
                        vehicle_lead_closure_by_technician_id: vehicle.vehicle_lead_closure_by_technician_id,
                        vehicle_installation_date: vehicle.vehicle_installation_date
                    };
                } else if (activeEditStep === 4) {
                    persistedVehiclesRef.current[vehicle.id] = {
                        ...persistedVehicle,
                        vehicle_total_sale_amount: vehicle.vehicle_total_sale_amount,
                        vehicle_transaction_id: vehicle.vehicle_transaction_id,
                        vehicle_payment_mode: vehicle.vehicle_payment_mode,
                        vehicle_transaction_type: vehicle.vehicle_transaction_type,
                        vehicle_original_transaction_amount: vehicle.vehicle_original_transaction_amount,
                        vehicle_allocation_amount: vehicle.vehicle_allocation_amount
                    };
                    setSavedPaymentModes((previous) => ({
                        ...previous,
                        [vehicle.id]: Boolean(String(vehicle.vehicle_payment_mode || '').trim())
                    }));
                } else {
                    persistedVehiclesRef.current[vehicle.id] = {
                        ...persistedVehicle,
                        vehicle_device_charge: vehicle.vehicle_device_charge,
                        vehicle_software_charge: vehicle.vehicle_software_charge,
                        vehicle_technician_charge: vehicle.vehicle_technician_charge,
                        vehicle_sim_charge: vehicle.vehicle_sim_charge,
                        vehicle_courier_charge: vehicle.vehicle_courier_charge,
                        vehicle_total_amount: vehicle.vehicle_total_amount,
                        vehicle_amount_paid: vehicle.vehicle_amount_paid,
                        vehicle_amount_pending: vehicle.vehicle_amount_pending,
                        vehicle_payment_status: vehicle.vehicle_payment_status
                    };
                }
            }

            setValidationAttempted(false);
            setTouchedFields({});
            setSuccess(response.data.message || 'Section saved successfully.');
            return true;
        } catch (err) {
            console.error('Customer section save error:', err);
            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Failed to save customer details.'
            );
            return false;
        } finally {
            setSaving(false);
        }
    };

    const handleIndependentEditSave = ({ advance = false, submitForVerification = false } = {}) => {
        const replacementForm = replacementForms[selectedEditVehicle?.id] || {};
        if (activeEditStep === 2 && replacementForm.replacement_type) {
            return saveIndependentEditSection();
        }
        return handleSave({ advance, submitForVerification });
    };

    const handlePreviousStep = async () => {
        if (activeEditStep <= 1) {
            return;
        }
        const previousStep = activeEditStep - 1;
        const hasUnsavedChanges = customerChanged || Object.values(changedVehicles)
            .some((changes) => Object.values(changes).some(Boolean));
        if (isIndependentEditMode) {
            setActiveEditStep(previousStep);
            setValidationAttempted(false);
            setTouchedFields({});
            return;
        }
        if (hasUnsavedChanges) {
            await handleSave({ navigateToStep: previousStep });
            return;
        }
        if (await loadCustomerDetails()) {
            setActiveEditStep(previousStep);
            setValidationAttempted(false);
            setTouchedFields({});
        }
    };

    const isPaymentPart2Unlocked = Boolean(
        Number(selectedEditVehicle?.vehicle_total_sale_amount || 0) > 0 &&
        (
            Boolean(savedPaymentModes[selectedEditVehicleId]) ||
            String(selectedEditVehicle?.vehicle_payment_status || '').trim() === 'Pending' ||
            String(selectedEditVehicle?.vehicle_payment_mode || '').trim() === ''
        )
    );

    const navigateEditStep = async (step) => {
        if (step === 5 && !isPaymentPart2Unlocked) {
            return;
        }

        const hasUnsavedChanges = customerChanged || Object.values(changedVehicles)
            .some((changes) => Object.values(changes).some(Boolean));
        if (hasUnsavedChanges && verificationDraftId > 0) {
            await handleSave({ navigateToStep: step });
            return;
        }

        if (step > activeEditStep) {
            setValidationAttempted(true);
            const firstError = getFirstActiveStepError();
            if (firstError) {
                triggerError(firstError[1]);
                focusInvalidField(firstError[0]);
                return;
            }
            if (activeEditStep === 2) {
                const validationVehicle = selectedEditVehicle;
                setSaving(true);
                const errors = await validateVehicleAvailability(validationVehicle);
                setSaving(false);
                if (validationVehicle) {
                    setAssetValidationErrors((previous) => ({
                        ...previous,
                        [validationVehicle.id]: errors
                    }));
                }
                const assetError = Object.entries(errors).find(([, message]) => message);
                if (assetError) {
                    triggerError(assetError[1]);
                    focusInvalidField(assetError[0]);
                    return;
                }
            }
        }

        setActiveEditStep(step);
        setValidationAttempted(false);
        setTouchedFields({});
        setError('');
        setSuccess('');
    };

    const customer = customerData.customer || {};
    const activeStepErrors = isEditMode ? getActiveStepErrors() : {};
    const existingOption = (options, id, labelKey, value = 'Unknown') => {
        if (!id || options.some((option) => String(option.id) === String(id))) {
            return options;
        }
        return [...options, { id, [labelKey]: value }];
    };
    const getSaleAmountOptions = (value) => {
        const options = masterData.saleAmounts.filter((item) =>
            !item.status || String(item.status).toLowerCase() === 'active'
        );
        if (value && !options.some((item) => Number(item.sale_amount) === Number(value))) {
            options.push({ id: `saved-${value}`, sale_amount: value, status: 'Inactive' });
        }
        return options;
    };

    if (!isEditMode) {
        const formatAmount = (amount) => {
            if (amount === null || amount === undefined || amount === '') {
                return '—';
            }
            const value = Number(amount);
            return Number.isFinite(value)
                ? `₹${value.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
                : amount;
        };
        const viewField = (label, value) => (
            <div key={label} style={fieldStyle}>
                <strong>{label}</strong>
                <span>{renderValue(value)}</span>
            </div>
        );
        const paymentField = (label, value) => viewField(
            label,
            value === null || value === undefined || value === '' ? value : formatAmount(value)
        );

        return (
            <div className="page-container">
                <header className="page-header" style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '16px', marginBottom: '20px' }}>
                        <div>
                            <h2 style={{ margin: 0 }}>Customer Details</h2>
                            <p className="page-subtitle" style={{ margin: '5px 0 0' }}>View customer and vehicle information</p>
                        </div>
                        <div style={{ display: 'flex', gap: '10px', flexWrap: 'wrap' }}>
                            {hasPermission('customers.edit') && (
                                <button type="button" className="btn btn-primary" onClick={() => navigate(`/customer-management/details/${customerId}/edit`, {
                                    state: location.state
                                })}>
                                    Edit Customer
                                </button>
                            )}
                            <button type="button" className="btn btn-secondary" onClick={handleBack}>
                                <ArrowLeft size={16} /> Back to Customer Details
                            </button>
                        </div>
                    </header>

                    {error && <div className="alert alert-danger" style={{ marginBottom: '16px' }}>{error}</div>}

                    {loading ? (
                        <div className="card" style={{ ...sectionCardStyle, maxWidth: 'none' }}>Loading customer details...</div>
                    ) : (
                        <>
                            <section className="card" style={{ ...sectionCardStyle, maxWidth: 'none', marginBottom: '16px' }}>
                                <div className="customer-section-title" style={{ marginBottom: '14px' }}>
                                    <UserRound size={19} />
                                    <h3>CUSTOMER DETAILS</h3>
                                </div>
                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(190px, 1fr))', gap: '10px' }}>
                                    {viewField('Platform', customer.platform_name)}
                                    {viewField('Username', customer.username)}
                                    {viewField('Primary Mobile No', customer.primary_mobile_no)}
                                    {viewField('Secondary Mobile No', customer.secondary_mobile_no)}
                                    {viewField('Email', customer.email)}
                                    {viewField('Location', customer.location)}
                                    {viewField('Pincode', customer.pincode)}
                                    {viewField('Customer Status', customer.status)}
                                </div>
                            </section>

                            <section className="card" style={{ ...sectionCardStyle, maxWidth: 'none', marginBottom: 0 }}>
                                <div className="customer-section-title" style={{ marginBottom: '14px' }}>
                                    <CarFront size={19} />
                                    <h3>VEHICLES ({vehicles.length})</h3>
                                </div>
                                {vehicles.length === 0 ? (
                                    <p style={{ margin: 0, color: '#64748b' }}>No vehicle details have been added for this customer.</p>
                                ) : (
                                    <div style={{ display: 'grid', gap: '9px' }}>
                                        {vehicles.map((vehicle, index) => {
                                            const isExpanded = String(expandedVehicleId) === String(vehicle.id);
                                            return (
                                                <article key={vehicle.id} style={{ border: '1px solid #e2e8f0', borderRadius: '13px', background: '#fff', overflow: 'hidden' }}>
                                                    <button
                                                        type="button"
                                                        aria-expanded={isExpanded}
                                                        onClick={() => setExpandedVehicleId(isExpanded ? null : vehicle.id)}
                                                        style={{
                                                            width: '100%',
                                                            display: 'flex',
                                                            alignItems: 'center',
                                                            justifyContent: 'space-between',
                                                            gap: '12px',
                                                            border: 0,
                                                            background: isExpanded ? '#f1f5f9' : '#fff',
                                                            padding: '13px 15px',
                                                            textAlign: 'left',
                                                            cursor: 'pointer'
                                                        }}
                                                    >
                                                        <span style={{ minWidth: 0 }}>
                                                            <strong style={{ display: 'block', marginBottom: '7px' }}>Vehicle {index + 1}</strong>
                                                            <span style={{ display: 'flex', flexWrap: 'wrap', gap: '8px 18px', color: '#475569', fontSize: '13px' }}>
                                                                <span>Vehicle No: {formatCustomerVehicleNo(vehicle)}</span>
                                                                <span>IMEI No: {renderValue(vehicle.imei_no)}</span>
                                                                <span>SIM No 1: {renderValue(vehicle.sim_no_1)}</span>
                                                            </span>
                                                        </span>
                                                        <ChevronDown
                                                            size={18}
                                                            style={{
                                                                flex: '0 0 auto',
                                                                transition: 'transform 160ms ease',
                                                                transform: isExpanded ? 'rotate(180deg)' : 'rotate(0)'
                                                            }}
                                                        />
                                                    </button>

                                                    {isExpanded && (
                                                        <div style={{ padding: '16px', borderTop: '1px solid #e2e8f0', display: 'grid', gap: '18px' }}>
                                                            <section>
                                                                <h4 style={{ margin: '0 0 10px' }}>VEHICLE DETAILS</h4>
                                                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '9px' }}>
                                                                    {viewField('Vehicle No', formatCustomerVehicleNo(vehicle))}
                                                                    {viewField('Vehicle Type', vehicle.vehicle_type)}
                                                                    {viewField('IMEI No', vehicle.imei_no)}
                                                                    {viewField('SIM No 1', vehicle.sim_no_1)}
                                                                    {viewField('SIM No 2', vehicle.sim_no_2)}
                                                                    {viewField('Device Model', vehicle.device_model)}
                                                                    {viewField('Validity', renderValidity(vehicle.validity_months))}
                                                                </div>
                                                            </section>

                                                            <section>
                                                                <h4 style={{ margin: '0 0 10px' }}>INSTALLATION</h4>
                                                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '9px' }}>
                                                                    {viewField('Installation Type', vehicle.vehicle_installation_type)}
                                                                    {viewField('Installation Person', vehicle.vehicle_installation_person)}
                                                                    {viewField('Installation Person Type', vehicle.vehicle_installation_person_type)}
                                                                    {viewField(
                                                                        'Lead Closure By',
                                                                        vehicle.vehicle_lead_closure_by_type === 'Technician'
                                                                            ? vehicle.vehicle_lead_closure_by_technician
                                                                            : (vehicle.vehicle_lead_closure_by_user || vehicle.vehicle_lead_closure)
                                                                    )}
                                                                    {viewField('Installation Date', vehicle.vehicle_installation_date)}
                                                                </div>
                                                            </section>

                                                            <section>
                                                                <h4 style={{ margin: '0 0 10px' }}>PAYMENT DETAILS - PART 1</h4>
                                                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '9px' }}>
                                                                    {paymentField('Total Sale Amount', vehicle.vehicle_total_sale_amount)}
                                                                    {viewField('Transaction ID', vehicle.vehicle_transaction_id)}
                                                                    {viewField('Payment Mode', vehicle.vehicle_payment_mode)}
                                                                </div>
                                                            </section>

                                                            <section>
                                                                <h4 style={{ margin: '0 0 10px' }}>PAYMENT DETAILS - PART 2</h4>
                                                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '9px' }}>
                                                                    {paymentField('Device Charge', vehicle.vehicle_device_charge)}
                                                                    {paymentField('Software Charge', vehicle.vehicle_software_charge)}
                                                                    {paymentField('Technician Charge', vehicle.vehicle_technician_charge)}
                                                                    {paymentField('SIM Charge', vehicle.vehicle_sim_charge)}
                                                                    {paymentField('Courier Charge', vehicle.vehicle_courier_charge)}
                                                                    {paymentField('Total Amount', vehicle.vehicle_total_amount)}
                                                                    {viewField('Cash Collection Recipient', vehicle.vehicle_cash_recipient_name)}
                                                                    {paymentField('Amount Paid', vehicle.vehicle_amount_paid)}
                                                                    {paymentField('Amount Pending', vehicle.vehicle_amount_pending)}
                                                                    {viewField('Payment Status', vehicle.vehicle_payment_status)}
                                                                    {viewField('Payment Mode', vehicle.vehicle_payment_mode)}
                                                                    {viewField(
                                                                        'Transaction IDs',
                                                                        getVehicleTransactionIds(
                                                                            vehicle,
                                                                            paymentLedgerByVehicle[vehicle.id]?.transactions || []
                                                                        )
                                                                    )}
                                                                </div>
                                                            </section>

                                                            {Array.isArray(vehicle.replacement_history) && vehicle.replacement_history.length > 0 && (
                                                                <section>
                                                                    <h4 style={{ margin: '0 0 10px' }}>REPLACEMENT HISTORY</h4>
                                                                    <div style={{ display: 'grid', gap: '10px' }}>
                                                                        {vehicle.replacement_history.map((replacement) => (
                                                                            <article key={replacement.id} style={{ border: '1px solid #e2e8f0', borderRadius: '10px', padding: '12px', background: '#f8fafc' }}>
                                                                                <strong>{replacement.replacement_type} · {formatDate(replacement.replacement_date)}</strong>
                                                                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '8px', marginTop: '10px', fontSize: '13px' }}>
                                                                                    {viewField('Old Device', `${replacement.old_device_model || '—'} / ${replacement.old_imei_no || '—'}`)}
                                                                                    {viewField('New Device', `${replacement.new_device_model || '—'} / ${replacement.new_imei_no || '—'}`)}
                                                                                    {viewField('SIM No 1', `${replacement.old_sim_no_1 || '—'} → ${replacement.new_sim_no_1 || '—'}`)}
                                                                                    {viewField('SIM No 2 (retained)', `${replacement.old_sim_no_2 || '—'} → ${replacement.new_sim_no_2 || '—'}`)}
                                                                                    {viewField('Old Installation Person', replacement.old_installation_person || '—')}
                                                                                    {viewField('Old Installation Type', replacement.old_installation_person_type || '—')}
                                                                                    {viewField('New Installation Person', replacement.new_installation_person || 'Direct')}
                                                                                    {viewField('New Installation Type', replacement.new_installation_person_type || '—')}
                                                                                    {viewField('Old Lead Closure By', replacement.old_lead_closure_by || '—')}
                                                                                    {viewField('New Lead Closure By', replacement.new_lead_closure_by || '—')}
                                                                                    {viewField('Old Installation Date', replacement.old_installation_date ? formatDate(replacement.old_installation_date) : '—')}
                                                                                    {viewField('New Installation Date', formatDate(replacement.new_installation_date))}
                                                                                    {paymentField('Replacement Total', replacement.replacement_total_amount)}
                                                                                    {paymentField('Replacement Paid', replacement.replacement_amount_paid)}
                                                                                    {paymentField('Replacement Balance', replacement.replacement_amount_pending)}
                                                                                    {viewField('Payment Status', replacement.replacement_payment_status)}
                                                                                    {viewField('Replaced By', replacement.replaced_by_name)}
                                                                                </div>
                                                                                {replacement.payments?.length > 0 && (
                                                                                    <div style={{ marginTop: '10px', fontSize: '13px' }}>
                                                                                        <strong>Replacement Payments</strong>
                                                                                        {replacement.payments.map((payment) => (
                                                                                            <div key={payment.id} style={{ marginTop: '5px', color: '#475569' }}>
                                                                                                {formatDate(payment.payment_date)} · ₹{Number(payment.amount || 0).toLocaleString('en-IN')} · {payment.payment_mode || '—'} · {payment.transaction_id || 'No transaction ID'} · {payment.created_by_name}
                                                                                            </div>
                                                                                        ))}
                                                                                    </div>
                                                                                )}
                                                                            </article>
                                                                        ))}
                                                                    </div>
                                                                </section>
                                                            )}
                                                        </div>
                                                    )}
                                                </article>
                                            );
                                        })}
                                    </div>
                                )}
                            </section>
                        </>
                    )}
            </div>
        );
    }

    return (
        <div className="page-container">
            <div
                className="page-header"
                style={{
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'space-between',
                    gap: '20px',
                    marginBottom: '20px'
                }}
            >
                <div>
                    <h2>Customer Details</h2>
                    <p className="page-subtitle" style={{ marginTop: '4px' }}>
                        {isEditMode ? 'Edit customer information' : 'View customer information'}
                    </p>
                </div>

                <div style={{ display: 'flex', gap: '10px', alignItems: 'center' }}>
                    {canAddVehicle && (
                        <button
                            type="button"
                            className="btn btn-primary"
                            onClick={handleAddVehicle}
                            disabled={saving}
                            style={{ display: 'inline-flex', alignItems: 'center', gap: '7px' }}
                        >
                            <Plus size={16} />
                            Add Vehicle
                        </button>
                    )}
                    <button
                        type="button"
                        className="btn btn-secondary"
                        onClick={isEditMode ? handleCancelEdit : handleBack}
                        style={{
                            display: 'inline-flex',
                            alignItems: 'center',
                            gap: '7px'
                        }}
                    >
                        <ArrowLeft size={16} />
                        {isEditMode ? 'Cancel' : 'Back'}
                    </button>

                </div>
            </div>

            {isEditMode && activeEditStep === 2 && vehicles.length > 1 && (
                <section className="card" style={sectionCardStyle}>
                    <div className="customer-section-title" style={{ marginBottom: '12px' }}>
                        <CarFront size={19} />
                        <h3>Select Vehicle to Edit</h3>
                    </div>
                    <div style={{ display: 'flex', flexWrap: 'wrap', gap: '8px' }}>
                        {vehicles.map((vehicle, index) => (
                            <button
                                key={vehicle.id}
                                type="button"
                                className={String(selectedEditVehicleId) === String(vehicle.id) ? 'btn btn-primary' : 'btn btn-secondary'}
                                onClick={() => {
                                    setSelectedEditVehicleId(vehicle.id);
                                    setValidationAttempted(false);
                                    setTouchedFields({});
                                }}
                            >
                                Vehicle {index + 1} - {formatCustomerVehicleNo(vehicle)}
                            </button>
                        ))}
                    </div>
                </section>
            )}

            <div
                className="card customer-step-card"
                style={{
                    marginBottom: '20px'
                }}
            >
                <div className="customer-stepper">
                    {[
                        { step: 1, label: 'Customer Details' },
                        { step: 2, label: 'Vehicle Details' },
                        { step: 3, label: 'Installation Details' },
                        { step: 4, label: 'Payment Part 1' },
                        { step: 5, label: 'Payment Part 2' }
                    ].map(({ step, label }, index) => {
                        const locked = step === 5 && !isPaymentPart2Unlocked;
                        const active = activeEditStep === step;
                        const completed = activeEditStep > step;
                        return (
                            <div key={step} style={{ display: 'contents' }}>
                                <button
                                    type="button"
                                    className={`customer-step ${active ? 'active' : completed ? 'completed' : ''}`}
                                    onClick={() => navigateEditStep(step)}
                                    disabled={locked || saving || loading}
                                    aria-current={active ? 'step' : undefined}
                                    title={locked ? 'Complete Payment Part 1 to unlock' : label}
                                    style={{
                                        border: 0,
                                        background: 'transparent',
                                        font: 'inherit',
                                        cursor: locked ? 'not-allowed' : 'pointer',
                                        opacity: locked ? 0.55 : 1
                                    }}
                                >
                                    <div className="step-circle">
                                        {locked ? <LockKeyhole size={14} /> : completed ? '✓' : step}
                                    </div>
                                    <span>{label}</span>
                                </button>
                                {index < 4 && (
                                    <div className={`step-line ${activeEditStep > step ? 'active-line' : ''}`} />
                                )}
                            </div>
                        );
                    })}
                </div>
            </div>

            {error && (
                <div className="alert alert-danger" style={{ marginBottom: '16px' }}>
                    {error}
                </div>
            )}

            {success && (
                <div className="alert alert-success" style={{ marginBottom: '16px' }}>
                    {success}
                </div>
            )}

            {verificationRejectionReason &&
                Object.keys(verificationRejectionReasonsByVehicle).length === 0 &&
                !(/\b(installation|technician|dealer|installer|closure)\b/i.test(verificationRejectionReason) && vehicles.length > 1) && (
                <div className="alert alert-warning" style={{ marginBottom: '16px' }}>
                    <strong>Rejection reason:</strong> {verificationRejectionReason}
                </div>
            )}

            {loading ? (
                <div className="card" style={sectionCardStyle}>
                    <p>Loading customer details...</p>
                </div>
            ) : (
                <>
                    {(!isEditMode || activeEditStep === 1) && (
                    <div className="card" style={sectionCardStyle}>
                        <div className="customer-section-title" style={{ marginBottom: '18px' }}>
                            <UserRound size={20} />
                            <h3>Customer Details</h3>
                        </div>
                        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '14px' }}>
                            {isEditMode ? (
                                <>
                                    <EditField label="Username" value={customer.username} onChange={(value) => updateCustomerField('username', value)} maxLength={100} {...fieldPresentation('username', activeStepErrors)} />
                                    <EditSelect
                                        label="Platform"
                                        value={customer.platform_id}
                                        onChange={(value) => updateCustomerField('platform_id', value)}
                                        options={existingOption(masterData.platforms, customer.platform_id, 'platform_name', customer.platform_name)}
                                        getValue={(option) => option.id}
                                        getLabel={(option) => option.platform_name}
                                        {...fieldPresentation('platform_id', activeStepErrors)}
                                    />
                                    <EditField label="Primary Mobile" value={customer.primary_mobile_no} onChange={(value) => updateCustomerField('primary_mobile_no', value)} inputMode="numeric" maxLength={10} {...fieldPresentation('primary_mobile_no', activeStepErrors)} />
                                    <EditField label="Secondary Mobile" value={customer.secondary_mobile_no} onChange={(value) => updateCustomerField('secondary_mobile_no', value)} inputMode="numeric" maxLength={10} {...fieldPresentation('secondary_mobile_no', activeStepErrors)} />
                                    <EditField label="Email" value={customer.email} onChange={(value) => updateCustomerField('email', value)} type="email" maxLength={150} {...fieldPresentation('email', activeStepErrors)} />
                                    <EditField label="Location" value={customer.location} onChange={(value) => updateCustomerField('location', value)} maxLength={150} {...fieldPresentation('location', activeStepErrors)} />
                                    <EditField label="Pincode" value={customer.pincode} onChange={(value) => updateCustomerField('pincode', value)} inputMode="numeric" maxLength={6} {...fieldPresentation('pincode', activeStepErrors)} />
                                    <EditSelect
                                        label="Status"
                                        value={customer.status}
                                        onChange={(value) => updateCustomerField('status', value)}
                                        options={['Active', 'Inactive']}
                                        getValue={(option) => option}
                                        getLabel={(option) => option}
                                        {...fieldPresentation('status', activeStepErrors)}
                                    />
                                </>
                            ) : (
                                <>
                                    <div style={fieldStyle}><strong>Username</strong><span>{renderValue(customer.username)}</span></div>
                                    <div style={fieldStyle}><strong>Platform</strong><span>{renderValue(customer.platform_name)}</span></div>
                                    <div style={fieldStyle}><strong>Primary Mobile</strong><span>{renderValue(customer.primary_mobile_no)}</span></div>
                                    <div style={fieldStyle}><strong>Secondary Mobile</strong><span>{renderValue(customer.secondary_mobile_no)}</span></div>
                                    <div style={fieldStyle}><strong>Email</strong><span>{renderValue(customer.email)}</span></div>
                                    <div style={fieldStyle}><strong>Location</strong><span>{renderValue(customer.location)}</span></div>
                                    <div style={fieldStyle}><strong>Pincode</strong><span>{renderValue(customer.pincode)}</span></div>
                                    <div style={fieldStyle}><strong>Status</strong><span>{renderValue(customer.status)}</span></div>
                                </>
                            )}
                        </div>
                    </div>
                    )}

                    {vehicles.map((vehicle, index) => isEditMode && (activeEditStep === 1 || String(selectedEditVehicleId) !== String(vehicle.id)) ? null : (
                        <div className="card" style={sectionCardStyle} key={vehicle.id}>
                            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '18px' }}>
                                <div className="customer-section-title" style={{ marginBottom: 0 }}>
                                    <CarFront size={20} />
                                    <h3>Vehicle {index + 1}</h3>
                                </div>
                                {canDeleteVehicle && (
                                    <button
                                        type="button"
                                        className="btn btn-outline"
                                        onClick={() => handleDeleteVehicle(vehicle.id)}
                                        style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}
                                    >
                                        <Trash2 size={15} />
                                        Delete Vehicle
                                    </button>
                                )}
                            </div>
                            {verificationRejectionReasonsByVehicle[String(vehicle.id)] && (
                                <div className="alert alert-warning" style={{ marginBottom: '16px' }}>
                                    <strong>Rejection reason:</strong> {verificationRejectionReasonsByVehicle[String(vehicle.id)]}
                                </div>
                            )}
                            {(!isEditMode || activeEditStep === 2) && (
                            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '14px' }}>
                                {isEditMode ? (
                                    <>
                                        <div>
                                            <EditField label="Vehicle No" value={vehicle.vehicle_no} onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_no', value)} maxLength={20} disabled={Boolean(replacementForms[vehicle.id]?.replacement_type)} {...fieldPresentation('vehicle_no', activeStepErrors, vehicle.id)} />
                                            <label style={{ display: 'flex', alignItems: 'center', gap: '8px', marginTop: '8px' }}>
                                                <input type="checkbox" checked={Boolean(vehicle.is_relay)} onChange={(event) => updateVehicleField(vehicle.id, 'is_relay', event.target.checked)} disabled={saving || Boolean(replacementForms[vehicle.id]?.replacement_type)} />
                                                Relay
                                            </label>
                                        </div>
                                        <EditField
                                            label="Vehicle Username"
                                            value={vehicle.vehicle_username || customer.username || ''}
                                            placeholder={customer.username ? `Default: ${customer.username}` : ''}
                                            onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_username', value)}
                                            maxLength={100}
                                            disabled={Boolean(replacementForms[vehicle.id]?.replacement_type)}
                                            {...fieldPresentation('vehicle_username', activeStepErrors, vehicle.id)}
                                        />
                                        <EditSelect
                                            label="Vehicle Platform"
                                            value={
                                                vehicle.vehicle_platform_id
                                                || customer.platform_id
                                                || ''
                                            }
                                            onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_platform_id', value)}
                                            options={[
                                                ...existingOption(
                                                    masterData.platforms,
                                                    vehicle.vehicle_platform_id || customer.platform_id,
                                                    'platform_name',
                                                    vehicle.vehicle_platform_name || customer.platform_name
                                                ),
                                                ...(canAddPlatform
                                                    ? [{ id: '__create_new__', platform_name: '+ Create New Platform' }]
                                                    : [])
                                            ]}
                                            getValue={(option) => option.id}
                                            getLabel={(option) => option.platform_name}
                                            disabled={Boolean(replacementForms[vehicle.id]?.replacement_type)}
                                            {...fieldPresentation('vehicle_platform_id', activeStepErrors, vehicle.id)}
                                        />
                                        {vehicle.vehicle_platform_id === '__create_new__' && (
                                            <input
                                                type="text"
                                                value={newVehiclePlatformName}
                                                onChange={(event) => setNewVehiclePlatformName(event.target.value.slice(0, 100))}
                                                placeholder="Enter new platform name"
                                                disabled={saving}
                                                style={inputStyle}
                                            />
                                        )}
                                        <EditSelect
                                            label="Vehicle Type"
                                            value={vehicle.vehicle_type_id}
                                            onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_type_id', value)}
                                            options={existingOption(masterData.vehicleTypes, vehicle.vehicle_type_id, 'vehicle_type', vehicle.vehicle_type)}
                                            getValue={(option) => option.id}
                                            getLabel={(option) => option.vehicle_type}
                                            disabled={Boolean(replacementForms[vehicle.id]?.replacement_type)}
                                            {...fieldPresentation('vehicle_type_id', activeStepErrors, vehicle.id)}
                                        />
                                        <EditSelect
                                            label="Device Model"
                                            value={vehicle.device_model_id}
                                            onChange={(value) => updateVehicleField(vehicle.id, 'device_model_id', value)}
                                            options={existingOption(masterData.deviceTypes, vehicle.device_model_id, 'device_type', vehicle.device_model)}
                                            getValue={(option) => option.id}
                                            getLabel={(option) => option.device_type}
                                            disabled={Boolean(replacementForms[vehicle.id]?.replacement_type)}
                                            {...fieldPresentation('device_model_id', activeStepErrors, vehicle.id)}
                                        />
                                        {isBharatAis140Model(
                                            masterData.deviceTypes.find((item) =>
                                                String(item.id) === String(vehicle.device_model_id)
                                            )?.device_type || vehicle.device_model
                                        ) && (
                                            <div>
                                                <label style={{ display: 'flex', alignItems: 'center', gap: '8px', marginTop: '28px' }}>
                                                    <input
                                                        type="checkbox"
                                                        checked={Boolean(vehicle.is_mines)}
                                                        onChange={(event) => updateVehicleField(vehicle.id, 'is_mines', event.target.checked)}
                                                        disabled={saving || Boolean(replacementForms[vehicle.id]?.replacement_type)}
                                                    />
                                                    Mines
                                                </label>
                                            </div>
                                        )}
                                        <div>
                                            <EditField label="IMEI No" value={vehicle.imei_no} onChange={(value) => updateVehicleField(vehicle.id, 'imei_no', value)} inputMode="numeric" maxLength={15} disabled={Boolean(replacementForms[vehicle.id]?.replacement_type)} {...fieldPresentation('imei_no', activeStepErrors, vehicle.id)} />
                                            <label style={{ display: 'flex', alignItems: 'center', gap: '8px', marginTop: '8px' }}>
                                                <input
                                                    type="checkbox"
                                                    checked={isEnabledFlag(vehicle.is_ipl)}
                                                    onChange={(event) => updateVehicleField(vehicle.id, 'is_ipl', event.target.checked)}
                                                    disabled={saving || Boolean(replacementForms[vehicle.id]?.replacement_type)}
                                                />
                                                IPL
                                            </label>
                                        </div>
                                        <EditField label="SIM No 1" value={vehicle.sim_no_1} onChange={(value) => updateVehicleField(vehicle.id, 'sim_no_1', value)} inputMode="numeric" maxLength={13} disabled={Boolean(replacementForms[vehicle.id]?.replacement_type)} {...fieldPresentation('sim_no_1', activeStepErrors, vehicle.id)} />
                                        <EditField label="SIM No 2" value={vehicle.sim_no_2} onChange={(value) => updateVehicleField(vehicle.id, 'sim_no_2', value)} inputMode="numeric" maxLength={13} disabled={Boolean(replacementForms[vehicle.id]?.replacement_type)} {...fieldPresentation('sim_no_2', activeStepErrors, vehicle.id)} />
                                        <EditSelect
                                            label="Validity"
                                            value={vehicle.validity_id}
                                            onChange={(value) => updateVehicleField(vehicle.id, 'validity_id', value)}
                                            options={existingOption(masterData.validities, vehicle.validity_id, 'months', vehicle.validity_months)}
                                            getValue={(option) => option.id}
                                            getLabel={(option) => `${option.months} Months`}
                                            disabled={Boolean(replacementForms[vehicle.id]?.replacement_type)}
                                            {...fieldPresentation('validity_id', activeStepErrors, vehicle.id)}
                                        />
                                    </>
                                ) : (
                                    <>
                                        <div style={fieldStyle}><strong>Vehicle No</strong><span>{formatCustomerVehicleNo(vehicle)}</span></div>
                                        <div style={fieldStyle}><strong>Vehicle Username</strong><span>{renderValue(vehicle.vehicle_username || customer.username)}</span></div>
                                        <div style={fieldStyle}><strong>Vehicle Platform</strong><span>{renderValue(vehicle.vehicle_platform_name || customer.platform_name)}</span></div>
                                        <div style={fieldStyle}><strong>Vehicle Type</strong><span>{renderValue(vehicle.vehicle_type)}</span></div>
                                        <div style={fieldStyle}><strong>Device Model</strong><span>{renderValue(vehicle.device_model)}</span></div>
                                        <div style={fieldStyle}><strong>IMEI No</strong><span>{renderValue(vehicle.imei_no)}</span></div>
                                        <div style={fieldStyle}><strong>SIM No 1</strong><span>{renderValue(vehicle.sim_no_1)}</span></div>
                                        <div style={fieldStyle}><strong>SIM No 2</strong><span>{renderValue(vehicle.sim_no_2)}</span></div>
                                        <div style={fieldStyle}><strong>Validity</strong><span>{renderValidity(vehicle.validity_months)}</span></div>
                                    </>
                                )}
                            </div>
                            )}
                            {isEditMode && activeEditStep === 2 && (
                                <section style={{ ...sectionCardStyle, marginTop: '22px', marginBottom: 0, background: '#f8fafc' }}>
                                    <div className="customer-section-title" style={{ marginBottom: '14px' }}>
                                        <Wrench size={18} />
                                        <h3>Device / SIM Replacement</h3>
                                    </div>
                                    <p style={{ margin: '0 0 14px', color: '#475569', fontSize: '13px' }}>
                                        Existing customer and vehicle records are retained. The selected asset mapping and replacement payment are saved as one transaction.
                                    </p>
                                    <EditSelect
                                        label="Replacement Type"
                                        value={replacementForms[vehicle.id]?.replacement_type || ''}
                                        onChange={(value) => setReplacementForms((previous) => ({
                                            ...previous,
                                            [vehicle.id]: {
                                                ...previous[vehicle.id],
                                                replacement_type: value,
                                                via_courier: previous[vehicle.id]?.via_courier ?? false,
                                                replacement_total_amount: previous[vehicle.id]?.replacement_type === 'Both Change (Device + SIM)'
                                                    && value !== 'Both Change (Device + SIM)'
                                                    ? getReplacementTotalAmount(previous[vehicle.id])
                                                    : previous[vehicle.id]?.replacement_total_amount,
                                                replacement_device_charge: value === 'Both Change (Device + SIM)'
                                                    ? previous[vehicle.id]?.replacement_device_charge ?? '0'
                                                    : previous[vehicle.id]?.replacement_device_charge ?? '',
                                                replacement_sim_charge: value === 'Both Change (Device + SIM)'
                                                    ? previous[vehicle.id]?.replacement_sim_charge ?? '0'
                                                    : previous[vehicle.id]?.replacement_sim_charge ?? '',
                                                request_key: previous[vehicle.id]?.replacement_type === value
                                                    ? previous[vehicle.id]?.request_key || createPaymentRequestKey()
                                                    : createPaymentRequestKey()
                                            }
                                        }))}
                                        options={['Device Change', 'SIM Change', 'Both Change (Device + SIM)']}
                                        getValue={(option) => option}
                                        getLabel={(option) => option}
                                        placeholder="No replacement"
                                    />
                                    {replacementForms[vehicle.id]?.replacement_type && (
                                        <label style={{ display: 'block', marginTop: '12px' }}>
                                            <input
                                                type="checkbox"
                                                checked={Boolean(replacementForms[vehicle.id]?.via_courier)}
                                                onChange={(event) => updateReplacementField(vehicle.id, 'via_courier', event.target.checked)}
                                            />
                                            {' '}Via Courier
                                        </label>
                                    )}
                                    {replacementForms[vehicle.id]?.replacement_type && (
                                        <>
                                            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '14px', margin: '14px 0' }}>
                                                <div style={fieldStyle}><strong>Existing Device</strong><span>{renderValue(vehicle.device_model)} · {renderValue(vehicle.imei_no)}</span></div>
                                                <div style={fieldStyle}><strong>Existing SIM No 1</strong><span>{renderValue(vehicle.sim_no_1)}</span></div>
                                                <div style={fieldStyle}><strong>SIM No 2 (retained)</strong><span>{renderValue(vehicle.sim_no_2)}</span></div>
                                            </div>
                                            <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '14px' }}>
                                                {['Device Change', 'Both Change (Device + SIM)'].includes(replacementForms[vehicle.id].replacement_type) && (
                                                    <>
                                                        <div style={fieldStyle}>
                                                            <strong>New Device Model</strong>
                                                            <span>Matched automatically from the entered IMEI in stock.</span>
                                                        </div>
                                                        <EditField
                                                            label="New IMEI No"
                                                            value={replacementForms[vehicle.id].new_imei_no || ''}
                                                            onChange={(value) => updateReplacementField(vehicle.id, 'new_imei_no', value.replace(/\D/g, '').slice(0, 15))}
                                                            inputMode="numeric"
                                                            maxLength={15}
                                                        />
                                                    </>
                                                )}
                                                {['SIM Change', 'Both Change (Device + SIM)'].includes(replacementForms[vehicle.id].replacement_type) && (
                                                    <EditField
                                                        label="New SIM No 1"
                                                        value={replacementForms[vehicle.id].new_sim_no_1 || ''}
                                                        onChange={(value) => updateReplacementField(vehicle.id, 'new_sim_no_1', value.replace(/\D/g, '').slice(0, 13))}
                                                        inputMode="numeric"
                                                        maxLength={13}
                                                    />
                                                )}
                                            </div>
                                            {replacementRequiresReactivation(vehicle) ? (
                                                <div style={{ marginTop: '18px', borderTop: '1px solid #e2e8f0', paddingTop: '16px' }}>
                                                    <h4 style={{ margin: '0 0 12px' }}>New Installation Details</h4>
                                                    <p style={{ margin: '0 0 12px', color: '#475569', fontSize: '13px' }}>
                                                        This SIM is Deactive. Enter the new installation details and validity to reactivate it.
                                                    </p>
                                                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '14px' }}>
                                                    <EditSelect
                                                        label="Installation Type"
                                                        value={replacementForms[vehicle.id].installation_person_type || ''}
                                                        onChange={(value) => setReplacementForms((previous) => ({
                                                            ...previous,
                                                            [vehicle.id]: {
                                                                ...previous[vehicle.id],
                                                                request_key: previous[vehicle.id]?.installation_person_type === value
                                                                    ? previous[vehicle.id]?.request_key || createPaymentRequestKey()
                                                                    : createPaymentRequestKey(),
                                                                installation_person_type: value,
                                                                installation_person_id: ''
                                                            }
                                                        }))}
                                                        options={installationTypes}
                                                        getValue={(option) => option}
                                                        getLabel={(option) => option}
                                                    />
                                                    {replacementForms[vehicle.id].installation_person_type === 'Technician' ? (
                                                        <EditSelect
                                                            label="Installation Person"
                                                            value={replacementForms[vehicle.id].installation_person_id || ''}
                                                            onChange={(value) => updateReplacementField(vehicle.id, 'installation_person_id', value)}
                                                            options={masterData.technicians}
                                                            getValue={(option) => option.id}
                                                            getLabel={(option) => option.technician_name}
                                                        />
                                                    ) : ['Onsite Dealer', 'Offsite Dealer'].includes(replacementForms[vehicle.id].installation_person_type) ? (
                                                        <EditSelect
                                                            label="Installation Person"
                                                            value={replacementForms[vehicle.id].installation_person_id || ''}
                                                            onChange={(value) => updateReplacementField(vehicle.id, 'installation_person_id', value)}
                                                            options={masterData.dealers.filter((dealer) => String(dealer.installation_status || '').toLowerCase() === (replacementForms[vehicle.id].installation_person_type === 'Onsite Dealer' ? 'onsite' : 'offsite'))}
                                                            getValue={(option) => option.id}
                                                            getLabel={(option) => option.dealer_name}
                                                        />
                                                    ) : null}
                                                    <div style={{ marginBottom: '12px' }}>
                                                        <strong>Lead Closure By</strong>
                                                        <div style={{ display: 'flex', gap: '16px', margin: '8px 0' }}>
                                                            {['ET Office', 'Technician'].map((leadClosureType) => (
                                                                <label key={leadClosureType} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={(replacementForms[vehicle.id].lead_closure_by_type || 'ET Office') === leadClosureType}
                                                                        onChange={() => {
                                                                            updateReplacementField(vehicle.id, 'lead_closure_by_type', leadClosureType);
                                                                            updateReplacementField(vehicle.id, 'lead_closure_by_user_id', '');
                                                                            updateReplacementField(vehicle.id, 'lead_closure_by_technician_id', '');
                                                                        }}
                                                                    />
                                                                    {leadClosureType}
                                                                </label>
                                                            ))}
                                                        </div>
                                                        {(replacementForms[vehicle.id].lead_closure_by_type || 'ET Office') === 'Technician' ? (
                                                            <EditSelect
                                                                label="Closure Technician"
                                                                value={replacementForms[vehicle.id].lead_closure_by_technician_id || ''}
                                                                onChange={(value) => updateReplacementField(vehicle.id, 'lead_closure_by_technician_id', value)}
                                                                options={masterData.technicians}
                                                                getValue={(option) => option.id}
                                                                getLabel={(option) => option.technician_name}
                                                            />
                                                        ) : (
                                                            <EditSelect
                                                                label="Closure User"
                                                                value={replacementForms[vehicle.id].lead_closure_by_user_id || ''}
                                                                onChange={(value) => updateReplacementField(vehicle.id, 'lead_closure_by_user_id', value)}
                                                                options={masterData.closureUsers}
                                                                getValue={(option) => option.id}
                                                                getLabel={(option) => option.employee_name || option.username}
                                                            />
                                                        )}
                                                    </div>
                                                    <EditField
                                                        label="Installation Date"
                                                        value={replacementForms[vehicle.id].installation_date || ''}
                                                        onChange={(value) => updateReplacementField(vehicle.id, 'installation_date', value)}
                                                        type="date"
                                                        max={getTodayDate()}
                                                    />
                                                    <EditSelect
                                                        label="New Validity"
                                                        value={replacementForms[vehicle.id].replacement_validity_id || ''}
                                                        onChange={(value) => updateReplacementField(vehicle.id, 'replacement_validity_id', value)}
                                                        options={masterData.validities.filter((validity) => String(validity.status || '').toLowerCase() === 'active')}
                                                        getValue={(option) => option.id}
                                                        getLabel={(option) => `${option.months} Months`}
                                                    />
                                                    </div>
                                                </div>
                                            ) : (
                                                <p style={{ margin: '16px 0 0', color: '#475569', fontSize: '13px' }}>
                                                    Existing installation date and validity will be kept.
                                                </p>
                                            )}
                                            <div style={{ marginTop: '18px', borderTop: '1px solid #e2e8f0', paddingTop: '16px' }}>
                                                <h4 style={{ margin: '0 0 12px' }}>Separate Replacement Payment</h4>
                                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '14px' }}>
                                                    {replacementForms[vehicle.id].replacement_type === 'Both Change (Device + SIM)' ? (
                                                        <>
                                                            <EditField
                                                                label="Replacement Device Charge"
                                                                value={replacementForms[vehicle.id].replacement_device_charge ?? '0'}
                                                                onChange={(value) => updateReplacementField(vehicle.id, 'replacement_device_charge', value)}
                                                                type="number"
                                                                min="0"
                                                                step="0.01"
                                                            />
                                                            <EditField
                                                                label="Replacement SIM Charge"
                                                                value={replacementForms[vehicle.id].replacement_sim_charge ?? '0'}
                                                                onChange={(value) => updateReplacementField(vehicle.id, 'replacement_sim_charge', value)}
                                                                type="number"
                                                                min="0"
                                                                step="0.01"
                                                            />
                                                            <div style={fieldStyle}>
                                                                <strong>Replacement Total Amount</strong>
                                                                <span>₹{(
                                                                    getReplacementTotalAmount(replacementForms[vehicle.id])
                                                                ).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</span>
                                                            </div>
                                                        </>
                                                    ) : (
                                                        <EditField
                                                            label="Replacement Total Amount"
                                                            value={replacementForms[vehicle.id].replacement_total_amount ?? ''}
                                                            onChange={(value) => updateReplacementField(vehicle.id, 'replacement_total_amount', value)}
                                                            type="number"
                                                            min="0"
                                                            step="0.01"
                                                        />
                                                    )}
                                                    <EditField
                                                        label="Amount Paid"
                                                        value={replacementForms[vehicle.id].replacement_amount_paid ?? ''}
                                                        onChange={(value) => updateReplacementField(vehicle.id, 'replacement_amount_paid', value)}
                                                        type="number"
                                                        min="0"
                                                        step="0.01"
                                                    />
                                                    <div style={fieldStyle}>
                                                        <strong>Replacement Balance</strong>
                                                        <span>₹{Math.max(0, getReplacementTotalAmount(replacementForms[vehicle.id]) - Number(replacementForms[vehicle.id].replacement_amount_paid || 0)).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</span>
                                                    </div>
                                                    <EditSelect
                                                        label="Payment Mode"
                                                        value={replacementForms[vehicle.id].payment_mode || ''}
                                                        onChange={(value) => updateReplacementField(vehicle.id, 'payment_mode', value)}
                                                        options={PAYMENT_MODES}
                                                        getValue={(option) => option}
                                                        getLabel={(option) => option}
                                                    />
                                                    <EditField
                                                        label="Transaction ID"
                                                        value={replacementForms[vehicle.id].transaction_id || ''}
                                                        onChange={(value) => updateReplacementField(vehicle.id, 'transaction_id', value)}
                                                        digitsOnly
                                                    />
                                                    <EditField
                                                        label="Payment Date"
                                                        value={replacementForms[vehicle.id].payment_date || ''}
                                                        onChange={(value) => updateReplacementField(vehicle.id, 'payment_date', value)}
                                                        type="date"
                                                        max={getTodayDate()}
                                                    />
                                                    <EditField
                                                        label="Payment Notes"
                                                        value={replacementForms[vehicle.id].notes || ''}
                                                        onChange={(value) => updateReplacementField(vehicle.id, 'notes', value)}
                                                    />
                                                </div>
                                            </div>
                                        </>
                                    )}
                                </section>
                            )}
                            {(!isEditMode || activeEditStep === 3) && (
                            <div style={{ marginTop: '22px', borderTop: '1px solid #e5e7eb', paddingTop: '18px' }}>
                                <div className="customer-section-title" style={{ marginBottom: '14px' }}>
                                    <Wrench size={18} />
                                    <h3>Installation</h3>
                                </div>
                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '14px' }}>
                                    {isEditMode ? (
                                        <>
                                            <EditSelect
                                                label="Installation Type"
                                                value={vehicle.vehicle_installation_type || ''}
                                                onChange={(value) => {
                                                    updateVehicleField(vehicle.id, 'vehicle_installation_type', value);
                                                    updateVehicleField(vehicle.id, 'vehicle_installation_person_id', '');
                                                }}
                                                options={installationTypes}
                                                getValue={(option) => option}
                                                getLabel={(option) => option}
                                                {...fieldPresentation('vehicle_installation_type', activeStepErrors, vehicle.id)}
                                            />
                                            {vehicle.vehicle_installation_type === 'Direct' ? null : vehicle.vehicle_installation_type === 'Technician' ? (
                                                <EditSelect
                                                    label="Installation Person"
                                                    value={vehicle.vehicle_installation_person_id}
                                                    onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_installation_person_id', value)}
                                                    options={existingOption(masterData.technicians, vehicle.vehicle_installation_person_id, 'technician_name', vehicle.vehicle_installation_person)}
                                                    getValue={(option) => option.id}
                                                    getLabel={(option) => option.technician_name}
                                                    {...fieldPresentation('vehicle_installation_person_id', activeStepErrors, vehicle.id)}
                                                />
                                            ) : (
                                                <EditSelect
                                                    label="Installation Person"
                                                    value={vehicle.vehicle_installation_person_id}
                                                    onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_installation_person_id', value)}
                                                    options={existingOption(
                                                        masterData.dealers.filter((dealer) => String(dealer.installation_status || '').toLowerCase() === (vehicle.vehicle_installation_type === 'Onsite Dealer' ? 'onsite' : 'offsite')),
                                                        vehicle.vehicle_installation_person_id,
                                                        'dealer_name',
                                                        vehicle.vehicle_installation_person
                                                    )}
                                                    getValue={(option) => option.id}
                                                    getLabel={(option) => option.dealer_name}
                                                    {...fieldPresentation('vehicle_installation_person_id', activeStepErrors, vehicle.id)}
                                                />
                                            )}
                                            <div style={fieldStyle}>
                                                <strong>Lead Closure By</strong>
                                                <div style={{ display: 'flex', gap: '16px', marginBottom: '8px' }}>
                                                    {['ET Office', 'Technician'].map((leadClosureType) => (
                                                        <label key={leadClosureType} style={{ display: 'inline-flex', alignItems: 'center', gap: '6px' }}>
                                                            <input
                                                                type="checkbox"
                                                                checked={(vehicle.vehicle_lead_closure_by_type || 'ET Office') === leadClosureType}
                                                                onChange={() => {
                                                                    updateVehicleField(vehicle.id, 'vehicle_lead_closure_by_type', leadClosureType);
                                                                    updateVehicleField(vehicle.id, 'vehicle_lead_closure_by_user_id', '');
                                                                    updateVehicleField(vehicle.id, 'vehicle_lead_closure_by_technician_id', '');
                                                                }}
                                                            />
                                                            {leadClosureType}
                                                        </label>
                                                    ))}
                                                </div>
                                                {(vehicle.vehicle_lead_closure_by_type || 'ET Office') === 'Technician' ? (
                                                    <EditSelect
                                                        label="Closure Technician"
                                                        value={vehicle.vehicle_lead_closure_by_technician_id}
                                                        onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_lead_closure_by_technician_id', value)}
                                                        options={existingOption(masterData.technicians, vehicle.vehicle_lead_closure_by_technician_id, 'technician_name', vehicle.vehicle_lead_closure_by_technician)}
                                                        getValue={(option) => option.id}
                                                        getLabel={(option) => option.technician_name}
                                                        {...fieldPresentation('vehicle_lead_closure_by_technician_id', activeStepErrors, vehicle.id)}
                                                    />
                                                ) : (
                                                    <EditSelect
                                                        label="Closure User"
                                                        value={vehicle.vehicle_lead_closure_by_user_id}
                                                        onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_lead_closure_by_user_id', value)}
                                                        options={existingOption(masterData.closureUsers, vehicle.vehicle_lead_closure_by_user_id, 'employee_name', vehicle.vehicle_lead_closure_by_user || vehicle.vehicle_lead_closure)}
                                                        getValue={(option) => option.id}
                                                        getLabel={(option) => option.employee_name || option.username}
                                                        {...fieldPresentation('vehicle_lead_closure_by_user_id', activeStepErrors, vehicle.id)}
                                                    />
                                                )}
                                            </div>
                                            <EditField label="Installation Date" value={vehicle.vehicle_installation_date} onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_installation_date', value)} type="date" max={getTodayDate()} {...fieldPresentation('vehicle_installation_date', activeStepErrors, vehicle.id)} />
                                        </>
                                    ) : (
                                        <>
                                            <div style={fieldStyle}><strong>Installation Type</strong><span>{renderValue(vehicle.vehicle_installation_type)}</span></div>
                                            <div style={fieldStyle}><strong>Installation Person</strong><span>{renderValue(vehicle.vehicle_installation_person)}</span></div>
                                            <div style={fieldStyle}><strong>Installation Person Type</strong><span>{renderValue(vehicle.vehicle_installation_person_type)}</span></div>
                                            <div style={fieldStyle}>
                                                <strong>Lead Closure By</strong>
                                                <span>{renderValue(
                                                    vehicle.vehicle_lead_closure_by_type === 'Technician'
                                                        ? vehicle.vehicle_lead_closure_by_technician
                                                        : (vehicle.vehicle_lead_closure_by_user || vehicle.vehicle_lead_closure)
                                                )}</span>
                                            </div>
                                            <div style={fieldStyle}><strong>Installation Date</strong><span>{formatDate(vehicle.vehicle_installation_date)}</span></div>
                                        </>
                                    )}
                                </div>
                            </div>
                            )}

                            {(!isEditMode || activeEditStep === 4) && (
                            <div style={{ marginTop: '22px', borderTop: '1px solid #e5e7eb', paddingTop: '18px' }}>
                                <div className="customer-section-title" style={{ marginBottom: '14px' }}>
                                    <Wallet size={18} />
                                    <h3>Payment Details - Part 1</h3>
                                </div>
                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '14px' }}>
                                    {isEditMode ? (
                                        <>
                                            <EditSelect
                                                label="Total Sale Amount"
                                                value={vehicle.vehicle_total_sale_amount}
                                                onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_total_sale_amount', value)}
                                                options={getSaleAmountOptions(vehicle.vehicle_total_sale_amount)}
                                                getValue={(option) => option.sale_amount}
                                                getLabel={(option) => `₹${Number(option.sale_amount).toLocaleString('en-IN')}`}
                                                placeholder="Select Sale Amount"
                                                {...fieldPresentation('vehicle_total_sale_amount', activeStepErrors, vehicle.id)}
                                            />
                                            <EditSelect
                                                label="Transaction Type"
                                                value={vehicle.vehicle_transaction_type || (vehicle.vehicle_transaction_id ? 'legacy' : 'new')}
                                                onChange={(value) => {
                                                    updateVehicleField(vehicle.id, 'vehicle_transaction_type', value);
                                                    updateVehicleField(vehicle.id, 'vehicle_original_transaction_amount', '');
                                                    updateVehicleField(vehicle.id, 'vehicle_allocation_amount', '');
                                                    setPaymentPart1LookupsByVehicle((previous) => ({
                                                        ...previous,
                                                        [vehicle.id]: { data: null, error: '' }
                                                    }));
                                                }}
                                                options={[
                                                    'new',
                                                    'existing',
                                                    ...((vehicle.vehicle_transaction_type === 'legacy' || (!vehicle.vehicle_transaction_type && vehicle.vehicle_transaction_id))
                                                        ? ['legacy']
                                                        : [])
                                                ]}
                                                getValue={(option) => option}
                                                getLabel={(option) => ({
                                                    new: 'New Transaction',
                                                    existing: 'Existing Transaction',
                                                    legacy: 'Saved Legacy Transaction'
                                                }[option])}
                                                {...fieldPresentation('vehicle_transaction_type', activeStepErrors, vehicle.id)}
                                            />
                                            <EditField
                                                label="Transaction ID"
                                                value={vehicle.vehicle_transaction_id}
                                                onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_transaction_id', value)}
                                                onBlur={() => lookupPart1ExistingTransaction(vehicle.id)}
                                                digitsOnly
                                                maxLength={6}
                                                {...fieldPresentation('vehicle_transaction_id', activeStepErrors, vehicle.id)}
                                            />
                                            <EditSelect
                                                label="Payment Mode"
                                                value={vehicle.vehicle_payment_mode}
                                                onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_payment_mode', value)}
                                                options={[...new Set([...PAYMENT_MODES, vehicle.vehicle_payment_mode].filter(Boolean))]}
                                                getValue={(option) => option}
                                                getLabel={(option) => option}
                                                {...fieldPresentation('vehicle_payment_mode', activeStepErrors, vehicle.id)}
                                            />
                                            {String(vehicle.vehicle_transaction_type || 'new') === 'new' && vehicle.vehicle_transaction_id && (
                                                <>
                                                    <EditField
                                                        label="Original Transaction Amount"
                                                        value={vehicle.vehicle_original_transaction_amount || ''}
                                                        onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_original_transaction_amount', value.replace(/[^0-9.]/g, '').slice(0, 12))}
                                                        type="number"
                                                        min="0.01"
                                                        step="0.01"
                                                        {...fieldPresentation('vehicle_original_transaction_amount', activeStepErrors, vehicle.id)}
                                                    />
                                                    <EditField
                                                        label="Amount Allocated to This Vehicle"
                                                        value={vehicle.vehicle_allocation_amount || ''}
                                                        onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_allocation_amount', value.replace(/[^0-9.]/g, '').slice(0, 12))}
                                                        type="number"
                                                        min="0.01"
                                                        step="0.01"
                                                        {...fieldPresentation('vehicle_allocation_amount', activeStepErrors, vehicle.id)}
                                                    />
                                                </>
                                            )}
                                            {String(vehicle.vehicle_transaction_type || 'new') === 'existing' && vehicle.vehicle_transaction_id && (
                                                <>
                                                    <EditField
                                                        label="Amount Allocated to This Vehicle"
                                                        value={vehicle.vehicle_allocation_amount || ''}
                                                        onChange={(value) => updateVehicleField(vehicle.id, 'vehicle_allocation_amount', value.replace(/[^0-9.]/g, '').slice(0, 12))}
                                                        type="number"
                                                        min="0.01"
                                                        step="0.01"
                                                        {...fieldPresentation('vehicle_allocation_amount', activeStepErrors, vehicle.id)}
                                                    />
                                                    {paymentPart1LookupsByVehicle[vehicle.id]?.error && (
                                                        <div style={{ gridColumn: '1 / -1', color: '#dc2626', fontSize: '13px' }}>
                                                            {paymentPart1LookupsByVehicle[vehicle.id].error}
                                                        </div>
                                                    )}
                                                    {paymentPart1LookupsByVehicle[vehicle.id]?.data && (
                                                        <div style={{ gridColumn: '1 / -1', display: 'flex', flexWrap: 'wrap', gap: '12px', color: '#475569', fontSize: '13px' }}>
                                                            <span>Original: ₹{Number(paymentPart1LookupsByVehicle[vehicle.id].data.original_amount || 0).toLocaleString('en-IN')}</span>
                                                            <span>Already allocated: ₹{Number(paymentPart1LookupsByVehicle[vehicle.id].data.already_allocated || 0).toLocaleString('en-IN')}</span>
                                                            <span>Available: ₹{Number(paymentPart1LookupsByVehicle[vehicle.id].data.available_balance || 0).toLocaleString('en-IN')}</span>
                                                        </div>
                                                    )}
                                                </>
                                            )}
                                        </>
                                    ) : (
                                        <>
                                            <div style={fieldStyle}><strong>Total Sale Amount</strong><span>{renderValue(vehicle.vehicle_total_sale_amount)}</span></div>
                                            <div style={fieldStyle}>
                                                <strong>Transaction IDs</strong>
                                                <span>{getVehicleTransactionIds(
                                                    vehicle,
                                                    paymentLedgerByVehicle[vehicle.id]?.transactions || []
                                                )}</span>
                                            </div>
                                            <div style={fieldStyle}><strong>Payment Mode</strong><span>{renderValue(vehicle.vehicle_payment_mode)}</span></div>
                                        </>
                                    )}
                                </div>
                            </div>
                            )}

                            {(!isEditMode || activeEditStep === 5) && (
                            <>
                            <div style={{ marginTop: '22px', borderTop: '1px solid #e5e7eb', paddingTop: '18px' }}>
                                <div className="customer-section-title" style={{ marginBottom: '14px' }}>
                                    <Wallet size={18} />
                                    <h3>Payment Details - Part 2</h3>
                                </div>
                                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: '14px' }}>
                                    {isEditMode ? (
                                        <>
                                            {[
                                                ['Device Charge', 'vehicle_device_charge'],
                                                ['Software Charge', 'vehicle_software_charge'],
                                                ['Technician Charge', 'vehicle_technician_charge'],
                                                ['SIM Charge', 'vehicle_sim_charge'],
                                                ['Courier Charge', 'vehicle_courier_charge']
                                            ].map(([label, field]) => (
                                                <EditField
                                                    key={field}
                                                    label={label}
                                                    value={!hasCompletedPaymentPart2(vehicle) && Number(vehicle[field]) === 0 ? '' : vehicle[field]}
                                                    onChange={(value) => updatePaymentPart2Field(vehicle.id, field, value)}
                                                    {...fieldPresentation(field, activeStepErrors, vehicle.id)}
                                                />
                                            ))}
                                            <div style={fieldStyle}>
                                                <strong>Total Amount</strong>
                                                <input
                                                    id="edit-field-vehicle_total_amount"
                                                    type="number"
                                                    value={getPaymentPart2Summary(vehicle).chargeTotal}
                                                    readOnly
                                                    style={inputStyle}
                                                    onBlur={() => markFieldTouched('vehicle_total_amount')}
                                                />
                                                {(validationAttempted || touchedFields.vehicle_total_amount) && activeStepErrors.vehicle_total_amount && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {activeStepErrors.vehicle_total_amount}</small>}
                                            </div>
                                            <div style={fieldStyle}>
                                                <strong>Cash Collection Recipient</strong>
                                                <label><input type="checkbox" checked={vehicle.vehicle_cash_recipient_type === 'Technician'} onChange={() => updateVehicleField(vehicle.id, 'vehicle_cash_recipient_type', vehicle.vehicle_cash_recipient_type === 'Technician' ? '' : 'Technician')} /> Cash to Technician</label>
                                                <label><input type="checkbox" checked={vehicle.vehicle_cash_recipient_type === 'Dealer'} onChange={() => updateVehicleField(vehicle.id, 'vehicle_cash_recipient_type', vehicle.vehicle_cash_recipient_type === 'Dealer' ? '' : 'Dealer')} /> Cash to Dealer</label>
                                                <label><input type="checkbox" checked={vehicle.vehicle_cash_recipient_type === 'ET'} onChange={() => updateVehicleField(vehicle.id, 'vehicle_cash_recipient_type', vehicle.vehicle_cash_recipient_type === 'ET' ? '' : 'ET')} /> Direct Cash to ET</label>
                                            </div>
                                            <div style={fieldStyle}>
                                                <strong>Amount Paid</strong>
                                                <span>₹{getPaymentPart2Summary(vehicle).amountPaid.toFixed(2)}</span>
                                            </div>
                                            <div style={fieldStyle}><strong>Amount Pending</strong><span>{getPaymentPart2Summary(vehicle).amountPending.toFixed(2)}</span></div>
                                            <div style={fieldStyle}><strong>Payment Status</strong><span>{getPaymentPart2Summary(vehicle).paymentStatus}</span></div>
                                            <div style={fieldStyle}><strong>Cash Recipient Name</strong><span>{renderValue(vehicle.vehicle_cash_recipient_name)}</span></div>
                                            <div style={fieldStyle}><strong>Payment Mode</strong><span>{renderValue(vehicle.vehicle_payment_mode)}</span></div>
                                            <div style={fieldStyle}><strong>Transaction ID</strong><span>{renderValue(vehicle.vehicle_transaction_id)}</span></div>
                                            {(paymentLedgerByVehicle[vehicle.id]?.transactions || []).length === 0 && (
                                                <section style={{ gridColumn: '1 / -1', marginTop: '8px', borderTop: '1px solid #e2e8f0', paddingTop: '14px' }}>
                                                    <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '12px', marginBottom: '12px' }}>
                                                        <div>
                                                            <strong>Vehicle Transaction Entries</strong>
                                                            <div style={{ color: '#64748b', fontSize: '13px', marginTop: '4px' }}>Amount Paid is the sum of these entries.</div>
                                                        </div>
                                                        <button type="button" className="btn btn-secondary" onClick={() => addPaymentEntry(vehicle.id)} disabled={saving}>
                                                            <Plus size={16} /> Add transaction
                                                        </button>
                                                    </div>
                                                    {(paymentEntriesByVehicle[vehicle.id] || []).map((entry, entryIndex) => {
                                                        const part1Id = String(
                                                            vehicle.payment_part1?.transaction_id
                                                            || vehicle.vehicle_transaction_id
                                                            || ''
                                                        );
                                                        const primaryAllocation = paymentLedgerByVehicle[vehicle.id]?.transactionAllocation;
                                                        const isPart1Transaction = entryIndex === 0
                                                            && Boolean(entry.transaction_id)
                                                            && (entry.transaction_id === part1Id
                                                                || entry.transaction_id === String(primaryAllocation?.transaction_id || ''));
                                                        const isSharedPart1Transaction = isPart1Transaction
                                                            && Boolean(primaryAllocation)
                                                            && entry.transaction_id === String(primaryAllocation.transaction_id);
                                                        return (
                                                            <div key={entry.request_key} style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))', gap: '12px', padding: '12px', marginBottom: '10px', border: '1px solid #e2e8f0', borderRadius: '10px', background: '#f8fafc' }}>
                                                                <EditSelect
                                                                    label="Transaction Type"
                                                                    value={entry.transaction_type}
                                                                    onChange={(value) => updatePaymentEntry(vehicle.id, entryIndex, 'transaction_type', value)}
                                                                    options={['new', 'existing', ...(entry.transaction_type === 'legacy' ? ['legacy'] : []), 'none']}
                                                                    getValue={(value) => value}
                                                                    getLabel={(value) => ({
                                                                        new: 'New Transaction',
                                                                        existing: 'Existing Transaction',
                                                                        legacy: 'Saved Legacy Transaction',
                                                                        none: 'No Transaction ID'
                                                                    }[value])}
                                                                    disabled={saving || isPart1Transaction}
                                                                />
                                                                <EditField
                                                                    label="Transaction ID"
                                                                    value={entry.transaction_id}
                                                                    onChange={(value) => updatePaymentEntry(vehicle.id, entryIndex, 'transaction_id', value)}
                                                                    digitsOnly
                                                                    maxLength={6}
                                                                    onBlur={() => lookupExistingPaymentEntry(vehicle.id, entry)}
                                                                    disabled={saving || isPart1Transaction}
                                                                />
                                                                <EditField
                                                                    label="Amount"
                                                                    value={entry.amount}
                                                                    onChange={(value) => updatePaymentEntry(vehicle.id, entryIndex, 'amount', value.replace(/[^0-9.]/g, '').slice(0, 12))}
                                                                    type="number"
                                                                    min="0"
                                                                    step="0.01"
                                                                    disabled={saving || isSharedPart1Transaction}
                                                                />
                                                                <EditSelect
                                                                    label="Payment Mode"
                                                                    value={entry.payment_mode}
                                                                    onChange={(value) => updatePaymentEntry(vehicle.id, entryIndex, 'payment_mode', value)}
                                                                    options={PAYMENT_MODES}
                                                                    getValue={(value) => value}
                                                                    getLabel={(value) => value}
                                                                    disabled={saving || isSharedPart1Transaction}
                                                                />
                                                                {entry.transaction_type === 'existing'
                                                                    && paymentEntryLookupsByVehicle[vehicle.id]?.[entry.request_key]?.data && (
                                                                    <div style={{ gridColumn: '1 / -1', display: 'flex', flexWrap: 'wrap', gap: '12px', color: '#475569', fontSize: '13px' }}>
                                                                        <span>Original: ₹{Number(paymentEntryLookupsByVehicle[vehicle.id][entry.request_key].data.original_amount || 0).toLocaleString('en-IN')}</span>
                                                                        <span>Already allocated: ₹{Number(paymentEntryLookupsByVehicle[vehicle.id][entry.request_key].data.already_allocated || 0).toLocaleString('en-IN')}</span>
                                                                        <span>Available: ₹{Number(paymentEntryLookupsByVehicle[vehicle.id][entry.request_key].data.available_balance || 0).toLocaleString('en-IN')}</span>
                                                                    </div>
                                                                )}
                                                                {paymentEntryLookupsByVehicle[vehicle.id]?.[entry.request_key]?.error && (
                                                                    <small style={{ gridColumn: '1 / -1', color: '#dc2626' }}>
                                                                        {paymentEntryLookupsByVehicle[vehicle.id][entry.request_key].error}
                                                                    </small>
                                                                )}
                                                                <EditField
                                                                    label="Payment Date"
                                                                    value={entry.payment_date}
                                                                    onChange={(value) => updatePaymentEntry(vehicle.id, entryIndex, 'payment_date', value)}
                                                                    type="date"
                                                                    max={getTodayDate()}
                                                                    disabled={saving}
                                                                />
                                                                <div style={{ display: 'flex', alignItems: 'end' }}>
                                                                    <button
                                                                        type="button"
                                                                        className="btn btn-secondary"
                                                                        onClick={() => removePaymentEntry(vehicle.id, entryIndex)}
                                                                        disabled={saving || isPart1Transaction}
                                                                    >
                                                                        Remove
                                                                    </button>
                                                                </div>
                                                            </div>
                                                        );
                                                    })}
                                                    {fieldPresentation('vehicle_amount_paid', activeStepErrors, vehicle.id).error && (
                                                        <small style={{ color: '#dc2626' }}>
                                                            {fieldPresentation('vehicle_amount_paid', activeStepErrors, vehicle.id).error}
                                                        </small>
                                                    )}
                                                </section>
                                            )}
                                        </>
                                    ) : (
                                        hasCompletedPaymentPart2(vehicle) ? <>
                                            <div style={fieldStyle}><strong>Device Charge</strong><span>{renderValue(vehicle.vehicle_device_charge)}</span></div>
                                            <div style={fieldStyle}><strong>Software Charge</strong><span>{renderValue(vehicle.vehicle_software_charge)}</span></div>
                                            <div style={fieldStyle}><strong>Technician Charge</strong><span>{renderValue(vehicle.vehicle_technician_charge)}</span></div>
                                            <div style={fieldStyle}><strong>SIM Charge</strong><span>{renderValue(vehicle.vehicle_sim_charge)}</span></div>
                                            <div style={fieldStyle}><strong>Courier Charge</strong><span>{renderValue(vehicle.vehicle_courier_charge)}</span></div>
                                            <div style={fieldStyle}><strong>Total Amount</strong><span>{renderValue(vehicle.vehicle_total_amount)}</span></div>
                                            <div style={fieldStyle}><strong>Cash Collection Recipient</strong><span>{renderValue(vehicle.vehicle_cash_recipient_name)}</span></div>
                                            <div style={fieldStyle}><strong>Amount Paid</strong><span>{renderValue(vehicle.vehicle_amount_paid)}</span></div>
                                            <div style={fieldStyle}><strong>Amount Pending</strong><span>{renderValue(vehicle.vehicle_amount_pending)}</span></div>
                                            <div style={fieldStyle}><strong>Payment Status</strong><span>{renderValue(vehicle.vehicle_payment_status)}</span></div>
                                            <div style={fieldStyle}><strong>Payment Mode</strong><span>{renderValue(vehicle.vehicle_payment_mode)}</span></div>
                                            <div style={fieldStyle}><strong>Transaction ID</strong><span>{renderValue(vehicle.vehicle_transaction_id)}</span></div>
                                        </>
                                        : <div className="alert alert-warning" style={{ gridColumn: '1 / -1', margin: 0 }}>
                                            Payment Part 2 has not been completed. Edit this customer to enter the charge breakdown.
                                        </div>
                                    )}
                                </div>
                            </div>
                            {(!isEditMode || activeEditStep === 5) &&
                                customerData.customer?.verification_status === 'Approved' &&
                                Number(vehicle.vehicle_payment_id) > 0 &&
                                hasCompletedPaymentPart2(vehicle) && (() => {
                                    const ledger = paymentLedgerByVehicle[vehicle.id] || { transactions: [] };
                                    const installment = installmentForms[vehicle.id] || {};
                                    const remaining = normalizeCurrency(vehicle.vehicle_amount_pending);
                                    return (
                                        <div className="customer-installments">
                                            <div className="customer-installments__header">
                                                <span className="customer-installments__icon"><Wallet size={20} /></span>
                                                <div>
                                                    <h3>Payment Installments</h3>
                                                    <p>Record an installment and submit it for Admin approval.</p>
                                                </div>
                                            </div>
                                            <div className="customer-installments__summary">
                                                <div className="customer-installments__metric">
                                                    <span className="customer-installments__metric-label">Total Amount</span>
                                                    <strong className="customer-installments__metric-value">₹{Number(vehicle.vehicle_total_amount || 0).toLocaleString('en-IN')}</strong>
                                                </div>
                                                <div className="customer-installments__metric">
                                                    <span className="customer-installments__metric-label">Amount Paid</span>
                                                    <strong className="customer-installments__metric-value">₹{Number(vehicle.vehicle_amount_paid || 0).toLocaleString('en-IN')}</strong>
                                                </div>
                                                <div className="customer-installments__metric customer-installments__metric--pending">
                                                    <span className="customer-installments__metric-label">Pending Amount</span>
                                                    <strong className="customer-installments__metric-value">₹{remaining.toLocaleString('en-IN')}</strong>
                                                </div>
                                                <div className="customer-installments__metric">
                                                    <span className="customer-installments__metric-label">Payment Status</span>
                                                    <span className="customer-installments__status">{vehicle.vehicle_payment_status || 'Pending'}</span>
                                                </div>
                                            </div>

                                            {installmentLoadErrors[vehicle.id] && (
                                                <div className="alert alert-danger">{installmentLoadErrors[vehicle.id]}</div>
                                            )}

                                            {remaining > 0 && (
                                                <form
                                                    onSubmit={(event) => {
                                                        event.preventDefault();
                                                        handleRecordInstallment(vehicle);
                                                    }}
                                                >
                                                    <div className="customer-installments__form">
                                                        <h4 className="customer-installments__form-title">Add a payment</h4>
                                                        <div className="customer-installments__fields">
                                                        <label className="customer-installments__field">
                                                            <span>Payment Amount</span>
                                                            <input
                                                                type="text"
                                                                inputMode="decimal"
                                                                value={installment.amount || ''}
                                                                onChange={(event) => updateInstallmentField(vehicle.id, 'amount', event.target.value.replace(/[^0-9.]/g, '').slice(0, 12))}
                                                                disabled={installmentSavingVehicleId === Number(vehicle.id)}
                                                            />
                                                        </label>
                                                        <label className="customer-installments__field">
                                                            <span>Payment Method</span>
                                                            <select
                                                                value={installment.paymentMode || ''}
                                                                onChange={(event) => updateInstallmentField(vehicle.id, 'paymentMode', event.target.value)}
                                                                disabled={installmentSavingVehicleId === Number(vehicle.id)}
                                                            >
                                                                <option value="">Select Payment Method</option>
                                                                {PAYMENT_MODES.map((mode) => <option key={mode} value={mode}>{mode}</option>)}
                                                            </select>
                                                        </label>
                                                        <label className="customer-installments__field">
                                                            <span>Transaction ID / UTR</span>
                                                            <input
                                                                type="text"
                                                                inputMode="numeric"
                                                                value={installment.transactionId || ''}
                                                                onChange={(event) => updateInstallmentField(vehicle.id, 'transactionId', event.target.value.replace(/\D/g, '').slice(0, 6))}
                                                                placeholder={installment.paymentMode === 'Cash' ? 'Optional for cash' : '6-digit transaction ID'}
                                                                disabled={installmentSavingVehicleId === Number(vehicle.id)}
                                                            />
                                                        </label>
                                                        <label className="customer-installments__field">
                                                            <span>Payment Date</span>
                                                            <DateInput
                                                                value={installment.paymentDate || ''}
                                                                onChange={(value) => updateInstallmentField(vehicle.id, 'paymentDate', value)}
                                                                disabled={installmentSavingVehicleId === Number(vehicle.id)}
                                                            />
                                                        </label>
                                                        <label className="customer-installments__field customer-installments__field--wide">
                                                            <span>Payment Notes <small>(Optional)</small></span>
                                                            <textarea
                                                                rows={2}
                                                                value={installment.notes || ''}
                                                                onChange={(event) => updateInstallmentField(vehicle.id, 'notes', event.target.value)}
                                                                disabled={installmentSavingVehicleId === Number(vehicle.id)}
                                                            />
                                                        </label>
                                                        </div>
                                                    <div className="customer-installments__form-actions">
                                                        <button
                                                            type="submit"
                                                            className="customer-installments__submit"
                                                            disabled={
                                                                installmentSavingVehicleId === Number(vehicle.id) ||
                                                                normalizeCurrency(installment.amount) <= 0 ||
                                                                normalizeCurrency(installment.amount) > remaining
                                                            }
                                                        >
                                                            {installmentSavingVehicleId === Number(vehicle.id) ? 'Submitting...' : 'Submit Installment for Approval'}
                                                        </button>
                                                    </div>
                                                    </div>
                                                </form>
                                            )}

                                            {(pendingInstallmentsByVehicle[vehicle.id] || []).length > 0 && (
                                                <div className="customer-installments__history">
                                                    <h4>Awaiting Admin Approval</h4>
                                                    <div className="customer-installments__table-wrap">
                                                    <table className="customer-installments__table">
                                                        <thead>
                                                            <tr>
                                                                <th>Payment Date</th>
                                                                <th>Amount</th>
                                                                <th>Method</th>
                                                                <th>Transaction ID / UTR</th>
                                                                <th>Verification Status</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            {pendingInstallmentsByVehicle[vehicle.id].map((request) => (
                                                                <tr key={request.id}>
                                                                    <td>{formatDate(request.payment_date)}</td>
                                                                    <td>₹{Number(request.amount || 0).toLocaleString('en-IN')}</td>
                                                                    <td>{request.payment_mode || '—'}</td>
                                                                    <td>{request.transaction_id || '—'}</td>
                                                                    <td><span className="customer-installments__badge">{request.status}</span></td>
                                                                </tr>
                                                            ))}
                                                        </tbody>
                                                    </table>
                                                    </div>
                                                    <p className="customer-installments__notice customer-installments__notice--pending">
                                                        Payment totals and transaction history change only after Admin approval.
                                                    </p>
                                                </div>
                                            )}

                                            <div className="customer-installments__history">
                                                <h4>Payment History</h4>
                                                <div className="customer-installments__table-wrap">
                                                <table className="customer-installments__table">
                                                    <thead>
                                                        <tr>
                                                            <th>Payment Date</th>
                                                            <th>Payment Amount</th>
                                                            <th>Payment Method</th>
                                                            <th>Transaction ID / UTR</th>
                                                            <th>Status</th>
                                                            <th>Notes</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        {ledger.transactions.length ? ledger.transactions.map((transaction) => (
                                                            <tr key={transaction.id}>
                                                                <td>{formatDate(transaction.payment_date)}</td>
                                                                <td>₹{Number(transaction.amount || 0).toLocaleString('en-IN')}</td>
                                                                <td>{transaction.payment_mode || '—'}</td>
                                                                <td>{transaction.transaction_id || '—'}</td>
                                                                <td>{transaction.payment_status || '—'}</td>
                                                                <td>{transaction.notes || '—'}</td>
                                                            </tr>
                                                        )) : (
                                                            <tr>
                                                                <td colSpan="6" className="customer-installments__empty">
                                                                    No payment transactions recorded yet.
                                                                </td>
                                                            </tr>
                                                        )}
                                                    </tbody>
                                                </table>
                                                </div>
                                            </div>
                                        </div>
                                    );
                                })()}
                            </>
                            )}
                        </div>
                    ))}
                    {vehicles.length === 0 && (!isEditMode || activeEditStep === 2) && (
                        <div className="card" style={sectionCardStyle}>
                            No vehicle details have been added for this customer.
                        </div>
                    )}

                    {isEditMode && (
                        <div style={{ display: 'flex', justifyContent: 'space-between', gap: '12px', marginTop: '8px' }}>
                            <button
                                type="button"
                                className="btn btn-secondary"
                                onClick={handlePreviousStep}
                                disabled={activeEditStep === 1 || saving || loading}
                            >
                                Previous
                            </button>
                            <div style={{ display: 'flex', gap: '10px' }}>
                                {activeEditStep < 5 && (
                                    <button
                                        type="button"
                                        className="btn btn-secondary"
                                        onClick={() => isIndependentEditMode
                                            ? handleIndependentEditSave({ advance: true })
                                            : handleSave({ advance: true })}
                                        disabled={saving || loading}
                                    >
                                        Move to Next
                                    </button>
                                )}
                                <button
                                    type="button"
                                    className="btn btn-primary"
                                    onClick={() => isIndependentEditMode
                                        ? handleIndependentEditSave({ submitForVerification: true })
                                        : handleSave({ submitForVerification: true })}
                                    disabled={saving || loading}
                                >
                                    {saving
                                        ? 'Saving...'
                                        : resumedSubmissionData?.source === 'customer_vehicle_replacement'
                                            ? 'Resubmit Replacement'
                                            : 'Submit for Verification'}
                                </button>
                            </div>
                        </div>
                    )}

                </>
            )}
            {confirmationDialog}
        </div>
    );
};

export default CustomerViewPage;
