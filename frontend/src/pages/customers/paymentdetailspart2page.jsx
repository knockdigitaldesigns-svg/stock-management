import { useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import {
    ArrowLeft,
    Plus,
    RefreshCw,
    ReceiptText
} from 'lucide-react';

import api from '../../services/api';
import { useAuth } from '../../context/AuthContext';
import { showGlobalError } from '../../context/ErrorContext';
import { useConfirmation } from '../../components/Modal/useConfirmation';
import { normalizeCurrency } from '../../utils/paymentValidation';
import { PAYMENT_MODES } from '../../constants/paymentModes';
import DateInput from '../../components/DateInput';
import { formatDate, getTodayDate } from '../../utils/date';
import {
    buildCustomerSubmission,
    ensureCustomerSubmissionData,
    saveCustomerDraft
} from '../../utils/customerSubmission';
import { isInstallationPersonRequired } from '../../utils/installationValidation';
import { lookupSharedPaymentTransaction } from '../../utils/customerPaymentTransactionLookup';
import './CustomerInstallments.css';

const initialForm = {
    deviceCharge: '',
    softwareCharge: '',
    technicianCharge: '',
    simCharge: '',
    courierCharge: '',
    amountPaid: '0',
    paymentMode: '',
    transactionId: '',
    cashToTechnician: false,
    cashToDealer: false,
    cashToEt: false
};

const createPaymentRequestKey = () =>
    globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}`;

const createPaymentEntry = (step4 = {}, amount = '') => {
    const allocation = step4.transaction_allocation || step4.transactionAllocation || null;
    const transactionId = String(
        step4.transactionId || step4.transaction_id || allocation?.transaction_id || ''
    );
    const transactionType = transactionId
        ? (step4.transactionType || step4.transaction_type || allocation?.transaction_type || 'legacy')
        : 'none';
    return {
        request_key: createPaymentRequestKey(),
        transaction_type: transactionType,
        transaction_id: transactionId,
        amount: amount === ''
            ? String(step4.allocationAmount || step4.allocation_amount || allocation?.allocated_amount || '')
            : String(amount),
        payment_mode: step4.paymentMode || step4.payment_mode || allocation?.payment_mode || (transactionId ? '' : 'Cash'),
        payment_date: getTodayDate()
    };
};

const PaymentDetailsPart2Page = () => {
    const navigate = useNavigate();
    const { customerId } = useParams();
    const { hasPermission } = useAuth();
    const { confirm, confirmationDialog } = useConfirmation();

    const [form, setForm] = useState(initialForm);
    const [transactionEntries, setTransactionEntries] = useState([]);
    const [transactionEntryLookups, setTransactionEntryLookups] = useState({});

    const [loading, setLoading] = useState(false);
    const [saving, setSaving] = useState(false);

    const [error, setError] = useState('');

    const triggerError = (msg) => {
        setError(msg);
        showGlobalError(msg);
    };
    const [success, setSuccess] = useState('');

    const [totalSaleAmount, setTotalSaleAmount] =
        useState(0);

    const [isEditMode, setIsEditMode] =
        useState(false);

    const [showPendingModal, setShowPendingModal] =
        useState(false);
    const [paymentId, setPaymentId] = useState(null);
    const [paymentSummary, setPaymentSummary] = useState({
        totalAmount: 0,
        amountPaid: 0,
        amountPending: 0,
        paymentStatus: 'Pending'
    });
    const [paymentTransactions, setPaymentTransactions] = useState([]);
    const [pendingInstallmentRequests, setPendingInstallmentRequests] = useState([]);
    const [paymentCanReceiveInstallments, setPaymentCanReceiveInstallments] = useState(false);
    const [allowInvalidAmountCorrection, setAllowInvalidAmountCorrection] = useState(false);
    const [installmentSaving, setInstallmentSaving] = useState(false);
    const [installment, setInstallment] = useState({
        amount: '',
        paymentMode: '',
        transactionId: '',
        paymentDate: getTodayDate(),
        notes: '',
        requestKey: createPaymentRequestKey()
    });

    const storageKey = customerId
        ? `customer_creation_${customerId}`
        : 'customer_creation_new';

    const canAddCustomer =
        hasPermission('customers.add');

    const canEditCustomer =
        hasPermission('customers.edit');

    /*
     * For an existing customer:
     * customers.edit permission required.
     */
    const hasSavePermission = isEditMode
        ? canEditCustomer
        : canAddCustomer;

    const getStoredStep4 = () => {
        try {
            const stored = JSON.parse(sessionStorage.getItem(storageKey) || '{}');

            return stored.step4 || {};
        } catch (err) {
            console.error(
                'Stored step 4 loading error:',
                err
            );

            return {};
        }
    };

    const applyPaymentHistory = (data) => {
        const paymentPart2 = data?.payment_part2 || {};
        const currentPaymentId = Number(paymentPart2.payment_id || data?.payment?.id || 0);
        const totalAmount = normalizeCurrency(paymentPart2.total_amount);
        const amountPaid = normalizeCurrency(paymentPart2.amount_paid);
        const amountPending = normalizeCurrency(paymentPart2.amount_pending);

        setPaymentId(currentPaymentId || null);
        setPaymentTransactions(data?.payment_transactions || []);
        setPendingInstallmentRequests(data?.payment_installment_requests || []);
        setPaymentCanReceiveInstallments(
            data?.customer?.verification_status === 'Approved'
        );
        setPaymentSummary({
            totalAmount,
            amountPaid,
            amountPending,
            paymentStatus: paymentPart2.payment_status || 'Pending'
        });
        setAllowInvalidAmountCorrection(totalAmount > 0 && amountPaid > totalAmount);

        return { totalAmount, amountPaid, amountPending };
    };

    const loadSavedPaymentPart2 = async () => {
        if (!customerId) {
            return;
        }

        setPaymentId(null);
        setPaymentTransactions([]);
        setPendingInstallmentRequests([]);
        setPaymentCanReceiveInstallments(false);
        setAllowInvalidAmountCorrection(false);
        setPaymentSummary({
            totalAmount: 0,
            amountPaid: 0,
            amountPending: 0,
            paymentStatus: 'Pending'
        });

        try {
            setLoading(true);
            setError('');

            const stored = await ensureCustomerSubmissionData(
                JSON.parse(sessionStorage.getItem(storageKey) || '{}'),
                customerId
            );

            if (stored.append_vehicle && !stored.resumed_verification) {
                setIsEditMode(false);
                const storedStep4 = stored.step4 || {};
                setTotalSaleAmount(normalizeCurrency(storedStep4.totalSaleAmount));
                setTransactionEntries([createPaymentEntry(storedStep4)]);
                setForm({
                    ...initialForm,
                    paymentMode: storedStep4.paymentMode || '',
                    transactionId: storedStep4.transactionId || ''
                });
                return;
            }

            if (stored.payment_part2) {
                const savedPart2 = stored.payment_part2;
                const existingCustomerId = Number(stored.existing_customer_id || 0);
                const savedTotalAmount = normalizeCurrency(savedPart2.total_amount);
                const savedAmountPaid = normalizeCurrency(savedPart2.amount_paid);
                const requestedPaymentId = Number(
                    savedPart2.payment_id ||
                    savedPart2.paymentId ||
                    stored.linked_payment_id ||
                    0
                );
                const requestedVehicleId = Number(
                    stored.vehicle_record_id ||
                    stored.linked_vehicle_id ||
                    stored.step2?.vehicle_record_id ||
                    stored.step2?.vehicle_id ||
                    stored.step2?.id ||
                    0
                );
                setIsEditMode(existingCustomerId > 0);
                setPaymentId(requestedPaymentId || null);
                setAllowInvalidAmountCorrection(
                    savedTotalAmount > 0 && savedAmountPaid > savedTotalAmount
                );
                setPaymentSummary({
                    totalAmount: savedTotalAmount,
                    amountPaid: savedAmountPaid,
                    amountPending: normalizeCurrency(savedPart2.amount_pending),
                    paymentStatus: savedPart2.payment_status || 'Pending'
                });
                setTotalSaleAmount(normalizeCurrency(
                    stored.step4?.totalSaleAmount || savedPart2.total_sale_amount
                ));
                setForm({
                    ...initialForm,
                    paymentMode: stored.step4?.paymentMode || savedPart2.payment_mode || '',
                    transactionId: stored.step4?.transactionId || savedPart2.transaction_id || '',
                    amountPaid: String(savedPart2.amount_paid ?? 0),
                    deviceCharge: String(savedPart2.device_charge ?? 0),
                    softwareCharge: String(savedPart2.software_charge ?? 0),
                    technicianCharge: String(savedPart2.technician_charge ?? 0),
                    simCharge: String(savedPart2.sim_charge ?? 0),
                    courierCharge: String(savedPart2.courier_charge ?? 0),
                    cashToTechnician: Boolean(savedPart2.cash_to_technician),
                    cashToDealer: Boolean(savedPart2.cash_to_dealer),
                    cashToEt: Boolean(savedPart2.cash_to_et)
                });
                setTransactionEntries(Array.isArray(savedPart2.transaction_entries)
                    ? savedPart2.transaction_entries.map((entry) => ({
                        request_key: entry.request_key || createPaymentRequestKey(),
                        transaction_type: entry.transaction_type || 'new',
                        transaction_id: String(entry.transaction_id || ''),
                        amount: String(entry.amount ?? ''),
                        payment_mode: entry.payment_mode || '',
                        payment_date: entry.payment_date || getTodayDate()
                    }))
                    : [createPaymentEntry(stored.step4 || {}, savedAmountPaid || '')]);
                if (existingCustomerId > 0) {
                    const shouldLoadHistory = !stored.resumed_verification
                        || requestedPaymentId > 0
                        || requestedVehicleId > 0;
                    if (shouldLoadHistory) {
                        const response = await api.get('/customers/details.php', {
                            params: {
                                customer_id: Number(customerId),
                                ...(requestedPaymentId > 0 ? { payment_id: requestedPaymentId } : {}),
                                ...(requestedVehicleId > 0 ? { vehicle_id: requestedVehicleId } : {})
                            }
                        });
                        if (!response.data?.success) {
                            throw new Error('Failed to load customer payment history.');
                        }
                        if (stored.resumed_verification) {
                            const historyData = response.data.data || {};
                            const savedOrLoadedValue = (field, camelField, loadedValue) => {
                                const savedValue = savedPart2[field] ?? savedPart2[camelField];
                                return savedValue !== undefined && savedValue !== null && savedValue !== ''
                                    ? savedValue
                                    : loadedValue;
                            };
                            const loadedPayment = historyData.payment_part2 || {};
                            const loadedDeviceCharge = savedOrLoadedValue(
                                'device_charge',
                                'deviceCharge',
                                loadedPayment.device_charge
                            );
                            const loadedSoftwareCharge = savedOrLoadedValue(
                                'software_charge',
                                'softwareCharge',
                                loadedPayment.software_charge
                            );
                            const loadedTechnicianCharge = savedOrLoadedValue(
                                'technician_charge',
                                'technicianCharge',
                                loadedPayment.technician_charge
                            );
                            const loadedSimCharge = savedOrLoadedValue(
                                'sim_charge',
                                'simCharge',
                                loadedPayment.sim_charge
                            );
                            const loadedCourierCharge = savedOrLoadedValue(
                                'courier_charge',
                                'courierCharge',
                                loadedPayment.courier_charge
                            );
                            const loadedTotalAmount = normalizeCurrency(savedOrLoadedValue(
                                'total_amount',
                                'totalAmount',
                                loadedPayment.total_amount
                            ));
                            const loadedAmountPaid = normalizeCurrency(savedOrLoadedValue(
                                'amount_paid',
                                'amountPaid',
                                loadedPayment.amount_paid
                            ));
                            const loadedAmountPending = Math.max(
                                loadedTotalAmount - loadedAmountPaid,
                                0
                            );
                            setForm((previous) => ({
                                ...previous,
                                deviceCharge: String(loadedDeviceCharge ?? 0),
                                softwareCharge: String(loadedSoftwareCharge ?? 0),
                                technicianCharge: String(loadedTechnicianCharge ?? 0),
                                simCharge: String(loadedSimCharge ?? 0),
                                courierCharge: String(loadedCourierCharge ?? 0),
                                amountPaid: String(loadedAmountPaid)
                            }));
                            setPaymentSummary({
                                totalAmount: loadedTotalAmount,
                                amountPaid: loadedAmountPaid,
                                amountPending: loadedAmountPending,
                                paymentStatus: loadedAmountPaid >= loadedTotalAmount && loadedAmountPaid > 0
                                    ? 'Paid'
                                    : loadedAmountPaid > 0
                                        ? 'Partially Paid'
                                        : (savedPart2.payment_status || 'Not Paid')
                            });
                            setPaymentId(
                                requestedPaymentId ||
                                Number(historyData.payment_part2?.payment_id || 0) ||
                                null
                            );
                            setPaymentTransactions(historyData.payment_transactions || []);
                            if (!Array.isArray(savedPart2.transaction_entries)
                                && (historyData.payment_transactions || []).length > 0) {
                                setTransactionEntries([]);
                            }
                            setPendingInstallmentRequests(historyData.payment_installment_requests || []);
                            setPaymentCanReceiveInstallments(
                                historyData.customer?.verification_status === 'Approved'
                            );
                        } else {
                            const { amountPaid } = applyPaymentHistory(response.data.data);
                            setForm((previous) => ({ ...previous, amountPaid: String(amountPaid) }));
                            setTransactionEntries((response.data.data?.payment_transactions || []).length > 0
                                ? []
                                : [createPaymentEntry(stored.step4 || {}, amountPaid || '')]);
                        }
                    }
                }
                return;
            }

            if (Number(customerId) < 0 || (stored.new_vehicle_flow && !stored.existing_customer_id)) {
                setIsEditMode(false);
                const storedStep4 = stored.step4 || {};
                setTotalSaleAmount(normalizeCurrency(storedStep4.totalSaleAmount));
                setTransactionEntries([createPaymentEntry(storedStep4)]);
                setForm({
                    ...initialForm,
                    paymentMode: storedStep4.paymentMode || '',
                    transactionId: storedStep4.transactionId || ''
                });
                return;
            }

            const response = await api.get(
                `/customers/details.php?customer_id=${encodeURIComponent(
                    customerId
                )}`
            );

            if (!response.data?.success) {
                throw new Error(
                    'Failed to load customer payment details.'
                );
            }

            const customer =
                response.data?.data?.customer || {};

            const paymentPart1 =
                response.data?.data?.payment_part1 || {};

            const paymentPart2 =
                response.data?.data?.payment_part2 || {};
            const { amountPaid: savedAmountPaid } = applyPaymentHistory(response.data.data);
            setTransactionEntries((response.data.data?.payment_transactions || []).length > 0
                ? []
                : [createPaymentEntry(stored.step4 || paymentPart1, savedAmountPaid || '')]);

            const cashCollection =
                response.data?.data?.cash_collection || {};

            const hasStoredStep4 =
                stored.step4 &&
                stored.step4.totalSaleAmount;

            const saleAmount = hasStoredStep4
                ? normalizeCurrency(
                    stored.step4.totalSaleAmount
                )
                : normalizeCurrency(
                    paymentPart1.total_sale_amount
                );

            /*
             * Customer ID means this is edit/open existing flow.
             */
            setIsEditMode(
                Boolean(customer.id || customerId)
            );

            setTotalSaleAmount(saleAmount);

            const formatValue = (value) => {
                return (
                    value !== null &&
                    value !== undefined
                )
                    ? String(value)
                    : '';
            };

            setForm({
                paymentMode:
                    hasStoredStep4
                        ? formatValue(
                            stored.step4.paymentMode
                        )
                        : formatValue(
                            paymentPart1.payment_mode
                        ),

                transactionId:
                    hasStoredStep4
                        ? formatValue(
                            stored.step4.transactionId
                        )
                        : formatValue(
                            paymentPart1.transaction_id
                        ),

                amountPaid:
                    formatValue(savedAmountPaid),

                deviceCharge:
                    formatValue(
                        paymentPart2.device_charge
                    ),

                softwareCharge:
                    formatValue(
                        paymentPart2.software_charge
                    ),

                technicianCharge:
                    formatValue(
                        paymentPart2.technician_charge
                    ),

                simCharge:
                    formatValue(
                        paymentPart2.sim_charge
                    ),

                courierCharge:
                    formatValue(
                        paymentPart2.courier_charge
                    ),

                cashToTechnician:
                    cashCollection.recipient_type === 'Technician',

                cashToDealer:
                    cashCollection.recipient_type === 'Dealer',

                cashToEt:
                    cashCollection.recipient_type === 'ET'
            });

            sessionStorage.setItem(
                storageKey,
                JSON.stringify({
                    ...stored,
                    customer_id:
                        Number(customerId),

                    step4: {
                        totalSaleAmount:
                            hasStoredStep4
                                ? formatValue(
                                    stored.step4
                                        .totalSaleAmount
                                )
                                : formatValue(
                                    paymentPart1
                                        .total_sale_amount
                                ),

                        transactionId:
                            hasStoredStep4
                                ? formatValue(
                                    stored.step4
                                        .transactionId
                                )
                                : formatValue(
                                    paymentPart1
                                        .transaction_id
                                ),

                        paymentMode:
                            hasStoredStep4
                                ? formatValue(
                                    stored.step4
                                        .paymentMode
                                )
                                : formatValue(
                                    paymentPart1
                                        .payment_mode
                                )
                    }
                })
            );
        } catch (err) {
            console.error(
                'Saved payment part 2 loading error:',
                err
            );

            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Failed to load saved payment details.'
            );
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        loadSavedPaymentPart2();
    }, [customerId]);

    const handleChange = (event) => {
        const { name, value } = event.target;

        let updatedValue = value;

        if (name === 'amountPaid') {
            updatedValue = value
                .replace(/[^0-9.]/g, '')
                .slice(0, 12);
        } else if (
            name === 'deviceCharge' ||
            name === 'softwareCharge' ||
            name === 'technicianCharge' ||
            name === 'simCharge' ||
            name === 'courierCharge'
        ) {
            updatedValue = value
                .replace(/[^0-9.]/g, '')
                .slice(0, 12);
        }

        setForm((previous) => ({
            ...previous,
            [name]: updatedValue
        }));

        setError('');
        setSuccess('');
    };

    const handleCashRecipientChange = (name) => {
        setForm((previous) => ({
            ...previous,
            cashToTechnician: name === 'cashToTechnician' ? !previous.cashToTechnician : false,
            cashToDealer: name === 'cashToDealer' ? !previous.cashToDealer : false,
            cashToEt: name === 'cashToEt' ? !previous.cashToEt : false
        }));
        setError('');
        setSuccess('');
    };

    const updateTransactionEntry = (index, field, value) => {
        const next = transactionEntries.map((entry, entryIndex) => (
            entryIndex === index
                ? { ...entry, [field]: value }
                : entry
        ));
        setTransactionEntries(next);
        if (field === 'transaction_id' || field === 'transaction_type') {
            setTransactionEntryLookups((previous) => ({
                ...previous,
                [next[index].request_key]: null
            }));
        }
        setForm((current) => ({
            ...current,
            amountPaid: String(next.reduce((total, entry) => total + normalizeCurrency(entry.amount), 0))
        }));
        setError('');
        setSuccess('');
    };

    const lookupExistingEntry = async (entry) => {
        const transactionId = String(entry.transaction_id || '');
        if (entry.transaction_type !== 'existing' || !/^[0-9]{6}$/.test(transactionId)) {
            return;
        }
        try {
            const stored = JSON.parse(sessionStorage.getItem(storageKey) || '{}');
            const result = await lookupSharedPaymentTransaction({
                transactionId,
                customerId: Number(stored.existing_customer_id || customerId || 0),
                paymentId,
                submissionId: Number(stored.draft_id || 0)
            });
            setTransactionEntryLookups((previous) => ({
                ...previous,
                [entry.request_key]: { data: result, error: '' }
            }));
        } catch (lookupError) {
            setTransactionEntryLookups((previous) => ({
                ...previous,
                [entry.request_key]: {
                    data: null,
                    error: lookupError.response?.data?.message || lookupError.message
                }
            }));
        }
    };

    const addTransactionEntry = () => {
        const next = [
            ...transactionEntries,
            {
                request_key: createPaymentRequestKey(),
                transaction_type: 'new',
                transaction_id: '',
                amount: '',
                payment_mode: '',
                payment_date: getTodayDate()
            }
        ];
        setTransactionEntries(next);
        setForm((current) => ({
            ...current,
            amountPaid: String(next.reduce((total, entry) => total + normalizeCurrency(entry.amount), 0))
        }));
    };

    const removeTransactionEntry = (index) => {
        const next = transactionEntries.filter((_, entryIndex) => entryIndex !== index);
        setTransactionEntries(next);
        setForm((current) => ({
            ...current,
            amountPaid: String(next.reduce((total, entry) => total + normalizeCurrency(entry.amount), 0))
        }));
    };

    const handleInstallmentChange = (event) => {
        const { name, value } = event.target;
        setInstallment((previous) => ({
            ...previous,
            [name]: name === 'amount'
                ? value.replace(/[^0-9.]/g, '').slice(0, 12)
                : value
        }));
        setError('');
        setSuccess('');
    };

    const handleRecordInstallment = async (event) => {
        event.preventDefault();
        const amount = normalizeCurrency(installment.amount);
        const paymentMode = installment.paymentMode;
        const transactionId = installment.transactionId.trim();

        if (!paymentCanReceiveInstallments || !paymentId) {
            triggerError('Installments can only be recorded for an approved customer payment.');
            return;
        }
        if (amount <= 0) {
            triggerError('Payment amount must be greater than zero.');
            return;
        }
        if (amount > paymentSummary.amountPending) {
            triggerError(`Payment amount cannot exceed the remaining balance of ₹${paymentSummary.amountPending.toLocaleString('en-IN')}.`);
            return;
        }
        if (!paymentMode) {
            triggerError('Select a payment method.');
            return;
        }
        if (!installment.paymentDate) {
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

        setInstallmentSaving(true);
        setError('');
        setSuccess('');
        try {
            const response = await api.post('/customers/payments/record_installment.php', {
                customer_id: Number(customerId),
                payment_id: paymentId,
                amount,
                payment_mode: paymentMode,
                transaction_id: transactionId,
                payment_date: installment.paymentDate,
                notes: installment.notes.trim(),
                request_key: installment.requestKey
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Failed to record customer payment.');
            }

            const result = response.data.data;
            setPendingInstallmentRequests((previous) => [
                ...previous.filter((request) => Number(request.id) !== Number(result.submission_id)),
                {
                    id: result.submission_id,
                    amount,
                    payment_mode: paymentMode,
                    transaction_id: transactionId || null,
                    payment_date: installment.paymentDate,
                    status: result.status
                }
            ]);
            setInstallment({
                amount: '',
                paymentMode: '',
                transactionId: '',
                paymentDate: getTodayDate(),
                notes: '',
                requestKey: createPaymentRequestKey()
            });
            setSuccess(response.data.message || 'Installment submitted for Admin verification.');
        } catch (err) {
            console.error('Customer installment payment error:', err);
            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Failed to record customer payment.'
            );
        } finally {
            setInstallmentSaving(false);
        }
    };

    const calculateChargeSummary = () => {
        const totalAmount =
            normalizeCurrency(form.deviceCharge) +
            normalizeCurrency(form.softwareCharge) +
            normalizeCurrency(form.technicianCharge) +
            normalizeCurrency(form.simCharge) +
            normalizeCurrency(form.courierCharge);

        const amountPaid = paymentTransactions.length > 0
            ? normalizeCurrency(form.amountPaid)
            : transactionEntries.reduce(
                (total, entry) => total + normalizeCurrency(entry.amount),
                0
            );

        const amountPending = Math.max(
            totalAmount - amountPaid,
            0
        );

        let paymentStatus = 'Not Paid';

        if (
            amountPaid > 0 &&
            amountPaid < totalAmount
        ) {
            paymentStatus = 'Partially Paid';
        } else if (
            amountPaid > 0 &&
            amountPaid >= totalAmount
        ) {
            paymentStatus = 'Paid';
        }

        return {
            totalAmount,
            amountPaid,
            amountPending,
            paymentStatus
        };
    };

    const summary = calculateChargeSummary();

    const saleLabel = `₹${Number(totalSaleAmount || 0).toLocaleString('en-IN')}`;
    const chargeFieldLabels = {
        deviceCharge: 'Device Charge',
        softwareCharge: 'Software Charge',
        technicianCharge: 'Technician Charge',
        simCharge: 'SIM Charge',
        courierCharge: 'Courier Charge'
    };
    const chargeErrors = Object.fromEntries(Object.entries(chargeFieldLabels).map(([field, label]) => [
        field,
        totalSaleAmount > 0 && normalizeCurrency(form[field]) > totalSaleAmount
            ? `${label} cannot exceed Total Sale Amount of ${saleLabel}.`
            : ''
    ]));
    const amountPaidError = summary.amountPaid > summary.totalAmount
        ? `Amount Paid cannot exceed Total Amount of ₹${summary.totalAmount.toLocaleString('en-IN')}.`
        : '';
    const totalMismatchError = totalSaleAmount > 0
        ? summary.totalAmount > totalSaleAmount
            ? `Total charges cannot exceed Total Sale Amount of ${saleLabel}.`
            : Math.abs(summary.totalAmount - totalSaleAmount) > 0.005
                ? `Total charges must equal Total Sale Amount of ${saleLabel}.`
                : ''
        : '';

    const totalSaleAmountMismatch =
        totalSaleAmount > 0 &&
        Math.abs(
            summary.totalAmount -
            totalSaleAmount
        ) > 0.005;

    const isAmountPaidDisabled =
        saving ||
        (paymentId && paymentTransactions.length > 0 && !allowInvalidAmountCorrection) ||
        totalSaleAmountMismatch ||
        totalSaleAmount <= 0;

    const validateForm = () => {
        if (!customerId) {
            return 'Customer ID is missing.';
        }

        if (!totalSaleAmount) {
            return (
                'Please complete Payment Details Part 1 first.'
            );
        }

        /*
         * Total Amount MUST equal Sale Amount.
         */
        if (totalMismatchError) return totalMismatchError;

        if (form.paymentMode && (form.amountPaid === '' || form.amountPaid === null || form.amountPaid === undefined)) {
            return 'Please enter Amount Paid.';
        }

        /*
         * Amount Paid can be 0.
         */
        if (summary.amountPaid < 0) {
            return 'Amount Paid cannot be negative.';
        }

        if (summary.amountPaid > summary.totalAmount) {
            return 'Amount Paid cannot exceed Total Amount.';
        }

        if (amountPaidError) return amountPaidError;

        if (paymentTransactions.length === 0) {
            for (const [index, entry] of transactionEntries.entries()) {
                const amount = normalizeCurrency(entry.amount);
                const transactionId = String(entry.transaction_id || '').trim();
                if (amount <= 0) {
                    if (transactionId) {
                        return `Enter an amount for transaction entry ${index + 1}.`;
                    }
                    continue;
                }
                if (!entry.payment_mode) {
                    return `Select a payment mode for transaction entry ${index + 1}.`;
                }
                if (!entry.payment_date || entry.payment_date > getTodayDate()) {
                    return `Enter a valid payment date for transaction entry ${index + 1}.`;
                }
                if (entry.payment_mode !== 'Cash' && !/^[0-9]{6}$/.test(transactionId)) {
                    return `Transaction entry ${index + 1} needs a 6-digit transaction ID.`;
                }
                if (transactionId && !/^[0-9]{6}$/.test(transactionId)) {
                    return `Transaction entry ${index + 1} needs a 6-digit transaction ID.`;
                }
                if (transactionId && !['new', 'existing', 'legacy'].includes(entry.transaction_type)) {
                    return `Select a transaction type for entry ${index + 1}.`;
                }
                if (entry.transaction_type === 'existing' && transactionId) {
                    const lookup = transactionEntryLookups[entry.request_key];
                    if (lookup?.error) {
                        return lookup.error;
                    }
                    if (lookup?.data && amount > Number(lookup.data.available_balance || 0)) {
                        return `Transaction entry ${index + 1} exceeds the available balance of ₹${Number(lookup.data.available_balance || 0).toLocaleString('en-IN')}.`;
                    }
                }
            }
        }

        return '';
    };

    // Detect pending-only mode: only total sale amount entered, all other fields blank/zero
    const isPendingOnlyMode =
        isEditMode &&
        Number(totalSaleAmount) > 0 &&
        !normalizeCurrency(form.deviceCharge) &&
        !normalizeCurrency(form.softwareCharge) &&
        !normalizeCurrency(form.technicianCharge) &&
        !normalizeCurrency(form.simCharge) &&
        !normalizeCurrency(form.courierCharge) &&
        !form.cashToTechnician &&
        !form.cashToDealer &&
        !form.cashToEt &&
        summary.amountPaid === 0 &&
        (!form.paymentMode || form.paymentMode === '' || form.paymentMode === '—') &&
        (!form.transactionId || form.transactionId === '' || form.transactionId === '—');

    const handleSaveCustomer = async (event) => {
        event.preventDefault();

        setError('');
        setSuccess('');

        if (!hasSavePermission) {
            triggerError(
                isEditMode
                    ? 'You do not have permission to edit customers.'
                    : 'You do not have permission to add customers.'
            );
            return;
        }

        // If pending-only mode, show the confirmation modal instead
        if (isPendingOnlyMode) {
            if (!customerId) {
                triggerError('Customer ID is missing.');
                return;
            }
            if (!totalSaleAmount) {
                triggerError('Please complete Payment Details Part 1 first.');
                return;
            }
            setShowPendingModal(true);
            return;
        }

        const validationError =
            validateForm();

        if (validationError) {
            triggerError(validationError);
            return;
        }

        try {
            setSaving(true);

            const stored = await ensureCustomerSubmissionData(
                JSON.parse(sessionStorage.getItem(storageKey) || '{}'),
                customerId
            );

            const step3 = stored.step3 || {};
            const step4 = stored.step4 || {};

            /*
             * Installation details must exist.
             * In EDIT mode the data already lives in the database — skip
             * the sessionStorage gate and let the backend validate.
             * In CREATE mode (sequential wizard), sessionStorage must have
             * the step3 fields before we can proceed.
             */
            if (
                !isEditMode && (
                    !step3.installation_person_type ||
                        (isInstallationPersonRequired(step3.installation_person_type) && !step3.installation_person_id) ||
                    !step3.lead_closure_by_user_id ||
                    !step3.installation_date
                )
            ) {
                throw new Error(
                    'Please complete the Installation Details step first.'
                );
            }

            const paymentPayload = {
                customer_id:
                    Number(customerId),
                payment_id:
                    paymentId ? Number(paymentId) : null,

                vehicle_id:
                    stored.new_vehicle_flow
                        ? Number(stored.vehicle_record_id || 0)
                        : 0,

                /*
                 * Explicitly identify Part 2.
                 */
                payment_step: 2,

                total_sale_amount:
                    totalSaleAmount,

                transaction_id:
                    form.transactionId ||
                    step4.transactionId ||
                    null,

                payment_mode:
                    form.paymentMode ||
                    step4.paymentMode ||
                    null,

                device_charge:
                    normalizeCurrency(
                        form.deviceCharge
                    ),

                software_charge:
                    normalizeCurrency(
                        form.softwareCharge
                    ),

                technician_charge:
                    normalizeCurrency(
                        form.technicianCharge
                    ),

                sim_charge:
                    normalizeCurrency(
                        form.simCharge
                    ),

                courier_charge:
                    normalizeCurrency(
                        form.courierCharge
                    ),

                cash_to_technician: form.cashToTechnician,
                cash_to_dealer: form.cashToDealer,
                cash_to_et: form.cashToEt,

                total_amount:
                    summary.totalAmount,

                amount_paid:
                    summary.amountPaid,

                transaction_entries: paymentTransactions.length > 0
                    ? []
                    : transactionEntries.filter((entry) => normalizeCurrency(entry.amount) > 0),

                amount_pending:
                    summary.amountPending,

                payment_status:
                    summary.paymentStatus
            };

            const submission = buildCustomerSubmission(stored, paymentPayload);
            const existingCustomerId = Number(submission.existing_customer_id || 0);
            const draftId = await saveCustomerDraft(
                stored.draft_id,
                existingCustomerId,
                submission
            );
            const response = await api.post('/customers/verification/submit.php', {
                submission_id: draftId,
                submission_data: submission
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Failed to submit customer for Admin verification.');
            }
            sessionStorage.setItem(storageKey, JSON.stringify({
                ...stored,
                draft_id: draftId,
                payment_part2: paymentPayload,
                verification_status: 'Pending Verification'
            }));
            setSuccess('Customer submitted successfully for Admin verification.');

            setTimeout(() => {
                navigate(
                    '/customer-management/details'
                );
            }, 400);
        } catch (err) {
            console.error(
                'Customer final save error:',
                err
            );

            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Failed to save customer payment details.'
            );
        } finally {
            setSaving(false);
        }
    };

    const handlePendingOk = async () => {
        setShowPendingModal(false);

        try {
            setSaving(true);
            setError('');

            const pendingPayload = {
                total_sale_amount: totalSaleAmount,
                transaction_id: null,
                payment_mode: null,
                device_charge: 0,
                software_charge: 0,
                technician_charge: 0,
                sim_charge: 0,
                courier_charge: 0,
                    cash_to_technician: false,
                    cash_to_dealer: false,
                    cash_to_et: false,
                total_amount: totalSaleAmount,
                amount_paid: 0,
                amount_pending: totalSaleAmount,
                payment_status: 'Pending'
            };

            const stored = await ensureCustomerSubmissionData(
                JSON.parse(sessionStorage.getItem(storageKey) || '{}'),
                customerId
            );
            const submission = buildCustomerSubmission(stored, pendingPayload);
            const existingCustomerId = Number(submission.existing_customer_id || 0);
            const draftId = await saveCustomerDraft(stored.draft_id, existingCustomerId, submission);
            const response = await api.post('/customers/verification/submit.php', {
                submission_id: draftId,
                submission_data: submission
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Failed to submit customer for Admin verification.');
            }
            sessionStorage.setItem(storageKey, JSON.stringify({
                ...stored,
                draft_id: draftId,
                payment_part2: pendingPayload,
                verification_status: 'Pending Verification'
            }));
            setShowPendingModal(false);
            setSuccess('Customer submitted successfully for Admin verification.');
            setTimeout(() => navigate('/customer-management/details'), 400);
        } catch (err) {
            console.error('Pending payment save error:', err);
            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Failed to save pending payment.'
            );
        } finally {
            setSaving(false);
        }
    };

    const handleReset = async () => {
        const confirmed = await confirm({
            title: 'Reset Payment Details',
            message: 'Are you sure you want to reset the payment details?',
            confirmLabel: 'Reset',
            confirmClassName: 'btn-danger'
        });

        if (!confirmed) {
            return;
        }

        setForm((previous) => ({
            ...previous,
            deviceCharge: '',
            softwareCharge: '',
            technicianCharge: '',
            simCharge: '',
            courierCharge: '',
            amountPaid: '',
            cashToTechnician: false,
            cashToDealer: false,
            cashToEt: false
        }));
        setTransactionEntries([createPaymentEntry(getStoredStep4())]);

        setError('');
        setSuccess('');
    };

    const handleBack = () => {
        navigate(
            `/customer-management/details/payment/${customerId}`
        );
    };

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
                    <h2>Payment Details</h2>

                    <p
                        className="page-subtitle"
                        style={{ marginTop: '4px' }}
                    >
                        Complete payment breakdown
                    </p>
                </div>

                <button
                    type="button"
                    className="btn btn-secondary"
                    onClick={handleBack}
                    disabled={saving}
                    style={{
                        display: 'inline-flex',
                        alignItems: 'center',
                        gap: '7px'
                    }}
                >
                    <ArrowLeft size={16} />
                    Back
                </button>
            </div>

            <div
                className="card customer-step-card"
                style={{ marginBottom: '20px' }}
            >
                <div className="customer-stepper">

                    <div
                        className="customer-step completed"
                        style={{ cursor: customerId ? 'pointer' : 'default' }}
                        onClick={() => {
                            if (customerId) {
                                navigate(`/customer-management/details/${customerId}`);
                            }
                        }}
                    >
                        <div className="step-circle">✓</div>
                        <span>Customer Details</span>
                    </div>

                    <div className="step-line active-line" />

                    <div
                        className="customer-step completed"
                        style={{ cursor: customerId ? 'pointer' : 'default' }}
                        onClick={() => {
                            if (customerId) {
                                navigate(`/customer-management/details/vehicle/${customerId}`);
                            }
                        }}
                    >
                        <div className="step-circle">✓</div>
                        <span>Vehicle Details</span>
                    </div>

                    <div className="step-line active-line" />

                    <div
                        className="customer-step completed"
                        style={{ cursor: customerId ? 'pointer' : 'default' }}
                        onClick={() => {
                            if (customerId) {
                                navigate(`/customer-management/details/installation/${customerId}`);
                            }
                        }}
                    >
                        <div className="step-circle">✓</div>
                        <span>Installation</span>
                    </div>

                    <div className="step-line active-line" />

                    <div
                        className="customer-step completed"
                        style={{ cursor: customerId ? 'pointer' : 'default' }}
                        onClick={() => {
                            if (customerId) {
                                navigate(`/customer-management/details/payment/${customerId}`);
                            }
                        }}
                    >
                        <div className="step-circle">✓</div>
                        <span>Payment</span>
                    </div>

                    <div className="step-line active-line" />

                    <div
                        className="customer-step active"
                        style={{ cursor: 'default' }}
                    >
                        <div className="step-circle">5</div>
                        <span>Payment Details</span>
                    </div>

                </div>

            </div>

            {error && (
                <div
                    className="alert alert-danger"
                    style={{ marginBottom: '16px' }}
                >
                    {error}
                </div>
            )}

            {success && (
                <div
                    className="alert alert-success"
                    style={{ marginBottom: '16px' }}
                >
                    {success}
                </div>
            )}

            {totalSaleAmountMismatch && (
                <div
                    className="alert alert-warning"
                    style={{ marginBottom: '16px' }}
                >
                    Total Amount must equal Total Sale Amount
                    {' '}
                    (
                    ₹
                    {totalSaleAmount.toLocaleString(
                        'en-IN'
                    )}
                    ).
                </div>
            )}

            <div className="card">

                <div className="customer-section-title">
                    <ReceiptText size={20} />
                    <h3>
                        Payment Details - Part 2
                    </h3>
                </div>

                {loading ? (
                    <div
                        style={{
                            padding: '20px',
                            textAlign: 'center'
                        }}
                    >
                        Loading payment data...
                    </div>
                ) : (
                    <form
                        onSubmit={
                            handleSaveCustomer
                        }
                    >

                        <div className="customer-vehicle-grid">

                            {/* ROW 1: Device Charge & Software Charge */}
                            <div className="form-group">
                                <label className="form-label">
                                    Device Charge
                                </label>

                                <input
                                    type="text"
                                    name="deviceCharge"
                                    value={
                                        form.deviceCharge
                                    }
                                    onChange={
                                        handleChange
                                    }
                                    className="form-control"
                                    placeholder="Enter device charge"
                                    disabled={saving}
                                />
                                {chargeErrors.deviceCharge && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {chargeErrors.deviceCharge}</small>}
                            </div>

                            <div className="form-group">
                                <label className="form-label">
                                    Software Charge
                                </label>

                                <input
                                    type="text"
                                    name="softwareCharge"
                                    value={
                                        form.softwareCharge
                                    }
                                    onChange={
                                        handleChange
                                    }
                                    className="form-control"
                                    placeholder="Enter software charge"
                                    disabled={saving}
                                />
                                {chargeErrors.softwareCharge && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {chargeErrors.softwareCharge}</small>}
                            </div>

                            {/* ROW 2: Technician Charge & SIM Charge */}
                            <div className="form-group">
                                <label className="form-label">
                                    Technician Charge
                                </label>

                                <input
                                    type="text"
                                    name="technicianCharge"
                                    value={
                                        form.technicianCharge
                                    }
                                    onChange={
                                        handleChange
                                    }
                                    className="form-control"
                                    placeholder="Enter technician charge"
                                    disabled={saving}
                                />
                                {chargeErrors.technicianCharge && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {chargeErrors.technicianCharge}</small>}
                            </div>

                            <div className="form-group">
                                <label className="form-label">
                                    SIM Charge
                                </label>

                                <input
                                    type="text"
                                    name="simCharge"
                                    value={
                                        form.simCharge
                                    }
                                    onChange={
                                        handleChange
                                    }
                                    className="form-control"
                                    placeholder="Enter SIM charge"
                                    disabled={saving}
                                />
                                {chargeErrors.simCharge && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {chargeErrors.simCharge}</small>}
                            </div>

                            {/* ROW 3: Courier Charge & Total Amount */}
                            <div className="form-group">
                                <label className="form-label">
                                    Courier Charge
                                </label>

                                <input
                                    type="text"
                                    name="courierCharge"
                                    value={
                                        form.courierCharge
                                    }
                                    onChange={
                                        handleChange
                                    }
                                    className="form-control"
                                    placeholder="Enter courier charge"
                                    disabled={saving}
                                />
                                {chargeErrors.courierCharge && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {chargeErrors.courierCharge}</small>}
                            </div>

                            <div className="form-group">
                                <label className="form-label">
                                    Total Amount
                                </label>

                                <input
                                    type="text"
                                    value={
                                        summary.totalAmount
                                    }
                                    className="form-control"
                                    readOnly
                                />
                                {totalMismatchError && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {totalMismatchError}</small>}
                            </div>

                            <div className="form-group">
                                <label className="form-label">Cash Collection Recipient</label>
                                <label style={{ display: 'flex', alignItems: 'center', gap: '8px', marginBottom: '8px' }}>
                                    <input
                                        type="checkbox"
                                        checked={form.cashToTechnician}
                                        onChange={() => handleCashRecipientChange('cashToTechnician')}
                                        disabled={saving}
                                    />
                                    Cash to Technician
                                </label>
                                <label style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
                                    <input
                                        type="checkbox"
                                        checked={form.cashToDealer}
                                        onChange={() => handleCashRecipientChange('cashToDealer')}
                                        disabled={saving}
                                    />
                                    Cash to Dealer
                                </label>
                                <label style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
                                    <input
                                        type="checkbox"
                                        checked={form.cashToEt}
                                        onChange={() => handleCashRecipientChange('cashToEt')}
                                        disabled={saving}
                                    />
                                    Direct Cash to ET
                                </label>
                                {(form.cashToTechnician || form.cashToDealer) && (
                                    <small style={{ display: 'block', marginTop: '8px', color: '#475569' }}>
                                        The selected installation person will be responsible for the full Overall Total Amount ({`₹${summary.totalAmount.toLocaleString('en-IN')}`}), not the Technician Charge.
                                    </small>
                                )}
                            </div>

                            {/* ROW 4: Amount Paid & Amount Pending */}
                            <div className="form-group">
                                <label className="form-label">
                                    Amount Paid
                                </label>

                                <input
                                    type="text"
                                    value={summary.amountPaid}
                                    className="form-control"
                                    readOnly
                                />
                                {amountPaidError && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {amountPaidError}</small>}
                            </div>

                            {paymentTransactions.length === 0 && (
                                <section style={{ marginTop: '22px', borderTop: '1px solid #e5e7eb', paddingTop: '18px' }}>
                                    <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: '12px', marginBottom: '14px' }}>
                                        <div>
                                            <h4 style={{ margin: 0 }}>Vehicle Transaction Entries</h4>
                                            <small style={{ color: '#64748b' }}>Amount Paid is calculated from these entries.</small>
                                        </div>
                                        <button type="button" className="btn btn-secondary" onClick={addTransactionEntry} disabled={saving}>
                                            <Plus size={16} /> Add transaction
                                        </button>
                                    </div>
                                    {transactionEntries.map((entry, index) => (
                                        <div key={entry.request_key} style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(160px, 1fr))', gap: '12px', padding: '14px', marginBottom: '12px', border: '1px solid #e2e8f0', borderRadius: '12px' }}>
                                            <label className="form-group">
                                                <span className="form-label">Transaction Type</span>
                                                <select
                                                    className="form-control"
                                                    value={entry.transaction_type}
                                                    onChange={(event) => updateTransactionEntry(index, 'transaction_type', event.target.value)}
                                                    disabled={saving || (index === 0 && Boolean(entry.transaction_id))}
                                                >
                                                    <option value="new">New Transaction</option>
                                                    <option value="existing">Existing Transaction</option>
                                                    {entry.transaction_type === 'legacy' && <option value="legacy">Saved Legacy Transaction</option>}
                                                    <option value="none">No Transaction ID</option>
                                                </select>
                                            </label>
                                            <label className="form-group">
                                                <span className="form-label">Transaction ID</span>
                                                <input
                                                    className="form-control"
                                                    value={entry.transaction_id}
                                                    onChange={(event) => updateTransactionEntry(index, 'transaction_id', event.target.value.replace(/\D/g, '').slice(0, 6))}
                                                    onBlur={() => lookupExistingEntry(entry)}
                                                    disabled={saving || (index === 0 && Boolean(entry.transaction_id))}
                                                    placeholder={entry.payment_mode === 'Cash' ? 'Optional for cash' : '6-digit ID'}
                                                    maxLength={6}
                                                />
                                            </label>
                                            <label className="form-group">
                                                <span className="form-label">Amount</span>
                                                <input
                                                    className="form-control"
                                                    type="number"
                                                    min="0.01"
                                                    step="0.01"
                                                    value={entry.amount}
                                                    onChange={(event) => updateTransactionEntry(index, 'amount', event.target.value.replace(/[^0-9.]/g, '').slice(0, 12))}
                                                    disabled={saving || isAmountPaidDisabled || (index === 0 && ['new', 'existing'].includes(entry.transaction_type) && Boolean(entry.transaction_id))}
                                                />
                                            </label>
                                            <label className="form-group">
                                                <span className="form-label">Payment Mode</span>
                                                <select
                                                    className="form-control"
                                                    value={entry.payment_mode}
                                                    onChange={(event) => updateTransactionEntry(index, 'payment_mode', event.target.value)}
                                                    disabled={saving || isAmountPaidDisabled || (index === 0 && ['new', 'existing'].includes(entry.transaction_type) && Boolean(entry.transaction_id))}
                                                >
                                                    <option value="">Select Payment Mode</option>
                                                    {PAYMENT_MODES.map((mode) => <option key={mode} value={mode}>{mode}</option>)}
                                                </select>
                                            </label>
                                            {entry.transaction_type === 'existing' && transactionEntryLookups[entry.request_key]?.data && (
                                                <div style={{ gridColumn: '1 / -1', display: 'flex', flexWrap: 'wrap', gap: '12px', color: '#475569', fontSize: '13px' }}>
                                                    <span>Original: ₹{Number(transactionEntryLookups[entry.request_key].data.original_amount || 0).toLocaleString('en-IN')}</span>
                                                    <span>Already allocated: ₹{Number(transactionEntryLookups[entry.request_key].data.already_allocated || 0).toLocaleString('en-IN')}</span>
                                                    <span>Available: ₹{Number(transactionEntryLookups[entry.request_key].data.available_balance || 0).toLocaleString('en-IN')}</span>
                                                </div>
                                            )}
                                            {transactionEntryLookups[entry.request_key]?.error && (
                                                <small style={{ gridColumn: '1 / -1', color: '#dc2626' }}>
                                                    {transactionEntryLookups[entry.request_key].error}
                                                </small>
                                            )}
                                            <label className="form-group">
                                                <span className="form-label">Payment Date</span>
                                                <DateInput
                                                    className="form-control"
                                                    value={entry.payment_date}
                                                    onChange={(value) => updateTransactionEntry(index, 'payment_date', value)}
                                                    max={getTodayDate()}
                                                    disabled={saving || isAmountPaidDisabled}
                                                />
                                            </label>
                                            <div style={{ display: 'flex', alignItems: 'end' }}>
                                                <button
                                                    type="button"
                                                    className="btn btn-secondary"
                                                    onClick={() => removeTransactionEntry(index)}
                                                    disabled={saving || (index === 0 && Boolean(entry.transaction_id))}
                                                >
                                                    Remove
                                                </button>
                                            </div>
                                        </div>
                                    ))}
                                </section>
                            )}

                            <div className="form-group">
                                <label className="form-label">
                                    Amount Pending
                                </label>

                                <input
                                    type="text"
                                    value={
                                        summary.amountPending
                                    }
                                    className="form-control"
                                    readOnly
                                />
                            </div>

                            {/* ROW 5: Payment Status & Payment Mode */}
                            <div className="form-group">
                                <label className="form-label">
                                    Payment Status
                                </label>

                                <input
                                    type="text"
                                    value={
                                        summary.paymentStatus
                                    }
                                    className="form-control"
                                    readOnly
                                />
                            </div>

                            <div className="form-group">
                                <label className="form-label">
                                    Payment Mode
                                </label>

                                <input
                                    type="text"
                                    value={
                                        form.paymentMode ||
                                        '—'
                                    }
                                    className="form-control"
                                    readOnly
                                />
                            </div>

                            {/* ROW 6: Transaction ID */}
                            <div className="form-group">
                                <label className="form-label">
                                    Transaction ID
                                </label>

                                <input
                                    type="text"
                                    value={
                                        form.transactionId ||
                                        '—'
                                    }
                                    className="form-control"
                                    readOnly
                                />
                            </div>

                        </div>

                        <div
                            className="customer-form-actions"
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                justifyContent: 'flex-end',
                                gap: '10px',
                                marginTop: '30px',
                                paddingTop: '20px',
                                borderTop:
                                    '1px solid #e5e7eb'
                            }}
                        >

                            <button
                                type="button"
                                className="btn btn-secondary"
                                onClick={handleBack}
                                disabled={saving}
                            >
                                <ArrowLeft size={16} />
                                Back
                            </button>

                            <button
                                type="button"
                                className="btn btn-secondary"
                                onClick={handleReset}
                                disabled={saving}
                            >
                                <RefreshCw size={16} />
                                Reset
                            </button>

                            <button
                                type="submit"
                                className="btn btn-primary"
                                disabled={
                                    saving ||
                                    !hasSavePermission ||
                                    (!isPendingOnlyMode && Boolean(totalMismatchError || amountPaidError || Object.values(chargeErrors).some(Boolean)))
                                }
                            >
                                {saving
                                    ? isEditMode
                                        ? 'Updating...'
                                        : 'Saving...'
                                    : isEditMode
                                        ? 'Update Customer'
                                        : 'Save Customer'}
                            </button>

                        </div>

                    </form>
                )}

            </div>

            {isEditMode && paymentId && (
                <div className="customer-installments">
                    <div className="customer-installments__header">
                        <span className="customer-installments__icon"><ReceiptText size={20} /></span>
                        <div>
                            <h3>Payment Installments</h3>
                            <p>Record an installment and submit it for Admin approval.</p>
                        </div>
                    </div>

                    <div className="customer-installments__summary">
                        <div className="customer-installments__metric">
                            <span className="customer-installments__metric-label">Total Amount</span>
                            <strong className="customer-installments__metric-value">₹{paymentSummary.totalAmount.toLocaleString('en-IN')}</strong>
                        </div>
                        <div className="customer-installments__metric">
                            <span className="customer-installments__metric-label">Amount Paid</span>
                            <strong className="customer-installments__metric-value">₹{paymentSummary.amountPaid.toLocaleString('en-IN')}</strong>
                        </div>
                        <div className="customer-installments__metric customer-installments__metric--pending">
                            <span className="customer-installments__metric-label">Pending Amount</span>
                            <strong className="customer-installments__metric-value">₹{paymentSummary.amountPending.toLocaleString('en-IN')}</strong>
                        </div>
                        <div className="customer-installments__metric">
                            <span className="customer-installments__metric-label">Payment Status</span>
                            <span className="customer-installments__status">{paymentSummary.paymentStatus}</span>
                        </div>
                    </div>

                    {paymentCanReceiveInstallments && paymentSummary.amountPending > 0 && (
                        <form onSubmit={handleRecordInstallment}>
                            <div className="customer-installments__form">
                                <h4 className="customer-installments__form-title">Add a payment</h4>
                                <div className="customer-installments__fields">
                                <label className="customer-installments__field" htmlFor="installment-amount">
                                    <span>Payment Amount</span>
                                    <input
                                        id="installment-amount"
                                        className="form-control"
                                        type="text"
                                        inputMode="decimal"
                                        name="amount"
                                        value={installment.amount}
                                        onChange={handleInstallmentChange}
                                        placeholder="Enter payment amount"
                                        disabled={installmentSaving}
                                        required
                                    />
                                </label>
                                <label className="customer-installments__field" htmlFor="installment-mode">
                                    <span>Payment Method</span>
                                    <select
                                        id="installment-mode"
                                        className="form-control"
                                        name="paymentMode"
                                        value={installment.paymentMode}
                                        onChange={handleInstallmentChange}
                                        disabled={installmentSaving}
                                        required
                                    >
                                        <option value="">Select Payment Method</option>
                                        {PAYMENT_MODES.map((mode) => (
                                            <option key={mode} value={mode}>{mode}</option>
                                        ))}
                                    </select>
                                </label>
                                <label className="customer-installments__field" htmlFor="installment-transaction-id">
                                    <span>Transaction ID / UTR</span>
                                    <input
                                        id="installment-transaction-id"
                                        className="form-control"
                                        type="text"
                                        name="transactionId"
                                        value={installment.transactionId}
                                        onChange={handleInstallmentChange}
                                        placeholder={installment.paymentMode === 'Cash' ? 'Optional for cash' : 'Enter 6-digit transaction ID'}
                                        maxLength={6}
                                        disabled={installmentSaving}
                                        required={Boolean(installment.paymentMode && installment.paymentMode !== 'Cash')}
                                    />
                                </label>
                                <label className="customer-installments__field" htmlFor="installment-date">
                                    <span>Payment Date</span>
                                    <DateInput
                                        id="installment-date"
                                        className="form-control"
                                        value={installment.paymentDate}
                                        disabled={installmentSaving}
                                        required
                                        onChange={(value) => setInstallment((previous) => ({
                                            ...previous,
                                            paymentDate: value
                                        }))}
                                    />
                                </label>
                                <label className="customer-installments__field customer-installments__field--wide" htmlFor="installment-notes">
                                    <span>Payment Notes <small>(Optional)</small></span>
                                    <textarea
                                        id="installment-notes"
                                        className="form-control"
                                        name="notes"
                                        value={installment.notes}
                                        onChange={handleInstallmentChange}
                                        rows={2}
                                        disabled={installmentSaving}
                                    />
                                </label>
                                </div>
                            <div className="customer-installments__form-actions">
                                <button
                                    type="submit"
                                    className="customer-installments__submit"
                                    disabled={
                                        installmentSaving ||
                                        normalizeCurrency(installment.amount) <= 0 ||
                                        normalizeCurrency(installment.amount) > paymentSummary.amountPending
                                    }
                                >
                                    {installmentSaving ? 'Submitting...' : 'Submit Installment for Approval'}
                                </button>
                            </div>
                            </div>
                        </form>
                    )}

                    {pendingInstallmentRequests.length > 0 && (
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
                                    {pendingInstallmentRequests.map((request) => (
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
                                {paymentTransactions.length > 0 ? paymentTransactions.map((transaction) => (
                                    <tr key={transaction.id}>
                                        <td>{formatDate(transaction.payment_date) || '—'}</td>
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
            )}

            {/* Pending Payment Confirmation Modal */}
            {showPendingModal && (
                <div
                    style={{
                        position: 'fixed',
                        inset: 0,
                        backgroundColor: 'rgba(0, 0, 0, 0.5)',
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                        zIndex: 9999
                    }}
                >
                    <div
                        style={{
                            backgroundColor: '#fff',
                            borderRadius: '10px',
                            padding: '32px 28px',
                            maxWidth: '420px',
                            width: '90%',
                            boxShadow: '0 8px 32px rgba(0,0,0,0.18)',
                            textAlign: 'center'
                        }}
                    >
                        <div
                            style={{
                                fontSize: '20px',
                                fontWeight: '600',
                                color: '#1e293b',
                                marginBottom: '12px'
                            }}
                        >
                            Submit for Admin Verification?
                        </div>
                        <p
                            style={{
                                color: '#64748b',
                                marginBottom: '28px',
                                fontSize: '15px',
                                lineHeight: '1.5'
                            }}
                        >
                            The customer will remain pending until an Admin approves the verification request.
                        </p>
                        <div
                            style={{
                                display: 'flex',
                                gap: '12px',
                                justifyContent: 'center'
                            }}
                        >
                            <button
                                type="button"
                                className="btn btn-secondary"
                                onClick={() => setShowPendingModal(false)}
                                disabled={saving}
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                className="btn btn-primary"
                                onClick={handlePendingOk}
                                disabled={saving}
                            >
                                {saving ? 'Submitting...' : 'Submit'}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {confirmationDialog}
        </div>
    );
};

export default PaymentDetailsPart2Page;