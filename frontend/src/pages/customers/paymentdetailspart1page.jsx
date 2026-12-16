import { useEffect, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import {
    ArrowLeft,
    ArrowRight,
    RefreshCw,
    Wallet
} from 'lucide-react';

import api from '../../services/api';
import { useAuth } from '../../context/AuthContext';
import { showGlobalError } from '../../context/ErrorContext';
import { usePaymentModes } from '../../constants/paymentModes';
import { useConfirmation } from '../../components/Modal/useConfirmation';
import {
    buildCustomerSubmission,
    commitCustomerSubmission,
    ensureCustomerSubmissionData,
    saveCustomerDraft
} from '../../utils/customerSubmission';
import { fetchAllPaginatedRecords } from '../../utils/fetchAllPaginatedRecords';

const initialForm = {
    totalSaleAmount: '',
    transactionId: '',
    paymentMode: '',
    transactionType: 'new',
    originalTransactionAmount: '',
    allocationAmount: ''
};

const PaymentDetailsPart1Page = () => {
    const paymentModeOptions = usePaymentModes();
    const navigate = useNavigate();
    const { customerId } = useParams();
    const { hasPermission } = useAuth();
    const { confirm, confirmationDialog } = useConfirmation();

    const [form, setForm] = useState(initialForm);
    const [saleAmounts, setSaleAmounts] = useState([]);

    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);

    const [error, setError] = useState('');

    const triggerError = (msg) => {
        setError(msg);
        showGlobalError(msg);
    };
    const [success, setSuccess] = useState('');
    const [showValidation, setShowValidation] = useState(false);
    const [showStep5BlockedModal, setShowStep5BlockedModal] = useState(false);
    const [showPendingSaveModal, setShowPendingSaveModal] = useState(false);
    const [transactionIdCheck, setTransactionIdCheck] = useState({
        value: '',
        status: 'idle',
        message: ''
    });
    const [transactionLookup, setTransactionLookup] = useState({
        value: '',
        status: 'idle',
        message: '',
        data: null
    });
    const [originalTransactionId, setOriginalTransactionId] = useState('');
    const [legacyTransactionId, setLegacyTransactionId] = useState(false);
    const [targetCustomerId, setTargetCustomerId] = useState(0);
    const [existingPaymentId, setExistingPaymentId] = useState(0);
    const [verificationSubmissionId, setVerificationSubmissionId] = useState(0);

    const [newVehicleFlow, setNewVehicleFlow] = useState(false);
    const isEditMode = Boolean(customerId) && !newVehicleFlow;

    const canAddCustomer = hasPermission('customers.add');
    const canEditCustomer = hasPermission('customers.edit');

    const hasEditPermission = isEditMode
        ? canEditCustomer
        : canAddCustomer;

    const storageKey = customerId
        ? `customer_creation_${customerId}`
        : 'customer_creation_new';

    const hasPaymentMode = Boolean(form.paymentMode);

    const isCashPayment =
        form.paymentMode === 'Cash';

    const shouldGoToPart2 =
        Boolean(form.paymentMode);

    const transactionIdCheckIsCurrent =
        transactionIdCheck.value === form.transactionId;
    const transactionIdCheckRequired =
        form.transactionType === 'new' &&
        Boolean(form.transactionId) &&
        !(legacyTransactionId && form.transactionId === originalTransactionId);
    const transactionIdAlreadyUsed =
        transactionIdCheckRequired &&
        transactionIdCheckIsCurrent &&
        transactionIdCheck.status === 'duplicate';
    const transactionIdCheckFailed =
        transactionIdCheckRequired &&
        transactionIdCheckIsCurrent &&
        transactionIdCheck.status === 'error';
    const transactionIdCheckPending =
        transactionIdCheckRequired &&
        (!transactionIdCheckIsCurrent ||
            transactionIdCheck.status === 'idle' ||
            transactionIdCheck.status === 'checking');
    const transactionLookupIsCurrent =
        transactionLookup.value === form.transactionId;
    const transactionLookupPending =
        form.transactionType === 'existing' &&
        Boolean(form.transactionId) &&
        (!transactionLookupIsCurrent ||
                transactionLookup.status === 'idle' ||
                transactionLookup.status === 'checking');
    const isLegacyTransaction =
        form.transactionType === 'legacy' &&
        legacyTransactionId &&
        form.transactionId === originalTransactionId;
    const hasAllocationTransaction =
        Boolean(form.transactionId) && !isLegacyTransaction;
    const currentTransactionDetails =
        transactionLookupIsCurrent && transactionLookup.status === 'available'
                ? transactionLookup.data
                : null;
    const allocationLimit = form.transactionType === 'existing'
        ? Number(currentTransactionDetails?.available_balance || 0)
        : Number(form.originalTransactionAmount || 0);
    const allocationAmount = Number(form.allocationAmount || 0);
    const allocationErrors = {
        originalAmount: form.transactionType === 'new' && hasAllocationTransaction
                && (!Number.isFinite(Number(form.originalTransactionAmount))
                    || Number(form.originalTransactionAmount) <= 0)
                ? 'Original Transaction Amount must be greater than zero.'
                : '',
        allocationAmount: form.transactionType === 'existing'
                && currentTransactionDetails
                && Number(currentTransactionDetails.available_balance || 0) <= 0
                ? 'Insufficient transaction balance: no amount remains to allocate.'
                : hasAllocationTransaction
                && (!Number.isFinite(allocationAmount) || allocationAmount <= 0)
                ? 'Amount allocated to this vehicle must be greater than zero.'
                : hasAllocationTransaction && allocationAmount > Number(form.totalSaleAmount || 0)
                    ? 'Vehicle allocation cannot exceed Total Sale Amount.'
                    : hasAllocationTransaction && allocationAmount > allocationLimit
                        ? form.transactionType === 'existing'
                            ? 'Vehicle allocation cannot exceed the available transaction balance.'
                            : 'Vehicle allocation cannot exceed the original transaction amount.'
                        : ''
    };

    const paymentErrors = {
        totalSaleAmount: showValidation && !form.totalSaleAmount ? 'Total Sale Amount is required.' : '',
        transactionId: form.transactionId && !/^\d{6}$/.test(form.transactionId)
            ? 'Transaction ID must contain exactly 6 digits.'
            : transactionIdAlreadyUsed
                ? 'Transaction ID is already in use.'
                : transactionIdCheckFailed
                    ? transactionIdCheck.message || 'Unable to verify this transaction ID.'
                    : form.transactionType === 'existing'
                        && transactionLookupIsCurrent
                        && transactionLookup.status === 'error'
                        ? transactionLookup.message || 'Unable to load this transaction.'
                    : form.transactionId && !form.paymentMode
                        ? 'Payment Mode is required when Transaction ID is entered.'
                        : '',
        paymentMode: form.paymentMode && form.paymentMode !== 'Cash' && !form.transactionId
            ? 'Transaction ID is required for this payment mode.'
            : ''
    };

    const loadSaleAmounts = async () => {
        try {
            setLoading(true);
            setError('');

            const saleAmountsData = await fetchAllPaginatedRecords(
                '/sale_amounts/list.php',
                'sale_amounts'
            );

            const activeSaleAmounts = saleAmountsData
                .filter((item) => {
                    if (!item) {
                        return false;
                    }

                    if (
                        item.status === undefined ||
                        item.status === null ||
                        item.status === ''
                    ) {
                        return true;
                    }

                    return (
                        String(item.status).toLowerCase() ===
                        'active'
                    );
                })
                .map((item) => ({
                    ...item,
                    sale_amount: Number(item.sale_amount)
                }));

            setSaleAmounts(activeSaleAmounts);
        } catch (err) {
            console.error(
                'Sale amount loading error:',
                err
            );

            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Failed to load sale amounts.'
            );
        } finally {
            setLoading(false);
        }
    };

    const loadSavedPaymentPart1 = async () => {
        setOriginalTransactionId('');
        setLegacyTransactionId(false);
        setTransactionLookup({
            value: '',
            status: 'idle',
            message: '',
            data: null
        });
        if (!customerId) {
            return;
        }

        try {
            const stored = JSON.parse(
                sessionStorage.getItem(storageKey) || '{}'
            );
            const routeCustomerId = Number(customerId) > 0 ? Number(customerId) : 0;
            const resolvedCustomerId = [
                stored.existing_customer_id,
                stored.linked_customer_id,
                routeCustomerId,
                stored.customer_id
            ].map(Number).find((id) => Number.isSafeInteger(id) && id > 0) || 0;
            setTargetCustomerId(resolvedCustomerId);
            const storedDraftId = Number(stored.draft_id);
            setVerificationSubmissionId(
                Number.isSafeInteger(storedDraftId) && storedDraftId > 0
                    ? storedDraftId
                    : 0
            );
            setExistingPaymentId(Number(
                stored.linked_payment_id ||
                stored.step4?.paymentId ||
                0
            ));

            const isAddingVehicle = stored.append_vehicle || (stored.new_vehicle_flow && !stored.existing_customer_id);
            if (Number(customerId) < 0 || isAddingVehicle) {
                setNewVehicleFlow(true);
                setForm({
                    ...initialForm,
                    ...(stored.step4 || {}),
                    transactionType: stored.step4?.transactionType || 'new'
                });
                return;
            }

            setNewVehicleFlow(false);

            const response = await api.get(
                `/customers/details.php?customer_id=${encodeURIComponent(
                    customerId
                )}`
            );

            if (!response.data?.success) {
                if (stored.step4) {
                    setForm({
                        totalSaleAmount:
                            stored.step4.totalSaleAmount ?? '',
                        transactionId:
                            stored.step4.transactionId ?? '',
                        paymentMode:
                            stored.step4.paymentMode ?? ''
                    });
                }

                return;
            }

            const paymentPart1 =
                response.data?.data?.payment_part1 || {};
            const savedTransactionId = String(paymentPart1.transaction_id ?? '').trim();
            const savedAllocation = paymentPart1.transaction_allocation || null;
            setOriginalTransactionId(savedTransactionId);
            setExistingPaymentId(Number(
                paymentPart1.payment_id ||
                response.data?.data?.payment_part2?.payment_id ||
                stored.linked_payment_id ||
                0
            ));

            const hasSavedPaymentRecord =
                Number(
                    paymentPart1.total_sale_amount ?? 0
                ) > 0 ||
                Boolean(paymentPart1.transaction_id) ||
                Boolean(paymentPart1.payment_mode);

            const nextForm = hasSavedPaymentRecord
                ? {
                    ...initialForm,
                    totalSaleAmount:
                        paymentPart1.total_sale_amount ?? '',
                    transactionId:
                        savedTransactionId,
                    paymentMode:
                        paymentPart1.payment_mode ?? '',
                    transactionType: savedAllocation
                        ? 'existing'
                        : savedTransactionId
                            ? 'legacy'
                            : 'new',
                    originalTransactionAmount: savedAllocation
                        ? String(savedAllocation.original_amount ?? '')
                        : '',
                    allocationAmount: savedAllocation
                        ? String(savedAllocation.allocated_amount ?? '')
                        : ''
                }
                : {
                    ...initialForm,
                    totalSaleAmount:
                        stored.step4?.totalSaleAmount ?? '',
                    transactionId:
                        stored.step4?.transactionId ?? '',
                    paymentMode:
                        stored.step4?.paymentMode ?? '',
                    transactionType: stored.step4?.transactionType || 'new',
                    originalTransactionAmount:
                        stored.step4?.originalTransactionAmount ?? '',
                    allocationAmount:
                        stored.step4?.allocationAmount ?? ''
                };

            setLegacyTransactionId(Boolean(hasSavedPaymentRecord && savedTransactionId && !savedAllocation));
            setForm(nextForm);

            sessionStorage.setItem(
                storageKey,
                JSON.stringify({
                    ...stored,
                    customer_id: Number(customerId),
                    step4: nextForm
                })
            );
        } catch (err) {
            console.error(
                'Saved payment part 1 loading error:',
                err
            );

            try {
                const stored = JSON.parse(
                    sessionStorage.getItem(storageKey) || '{}'
                );

                if (stored.step4) {
                    const transactionId = String(stored.step4.transactionId || '');
                    const transactionType = stored.step4.transactionType || (transactionId ? 'legacy' : 'new');
                    setOriginalTransactionId(transactionId);
                    setLegacyTransactionId(transactionType === 'legacy');
                    setForm({
                        ...initialForm,
                        totalSaleAmount:
                            stored.step4.totalSaleAmount ?? '',
                        transactionId,
                        paymentMode:
                            stored.step4.paymentMode ?? '',
                        transactionType,
                        originalTransactionAmount:
                            stored.step4.originalTransactionAmount ?? '',
                        allocationAmount:
                            stored.step4.allocationAmount ?? ''
                    });
                }
            } catch (fallbackErr) {
                console.error(
                    'Payment part 1 fallback error:',
                    fallbackErr
                );
            }
        }
    };

    useEffect(() => {
        loadSaleAmounts();
        loadSavedPaymentPart1();
    }, [customerId]);

    useEffect(() => {
        const transactionId = String(form.transactionId || '');
        if (form.transactionType !== 'new'
            || !/^[0-9]{6}$/.test(transactionId)
            || (legacyTransactionId && transactionId === originalTransactionId)) {
            return undefined;
        }

        let isCurrentRequest = true;

        const timer = window.setTimeout(async () => {
            try {
                const response = await api.get('/customers/payments/check_transaction_id.php', {
                    params: { transaction_id: transactionId },
                    skipGlobalError: true
                });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to verify this transaction ID.');
                }
                if (isCurrentRequest) {
                    setTransactionIdCheck({
                        value: transactionId,
                        status: response.data?.data?.available ? 'available' : 'duplicate',
                        message: response.data?.message || ''
                    });
                }
            } catch (checkError) {
                console.error('Transaction ID check error:', checkError);
                if (isCurrentRequest) {
                    setTransactionIdCheck({
                        value: transactionId,
                        status: 'error',
                        message: checkError.response?.data?.message
                            || checkError.message
                            || 'Unable to verify this transaction ID.'
                    });
                }
            }
        }, 250);

        return () => {
            isCurrentRequest = false;
            window.clearTimeout(timer);
        };
    }, [form.transactionId, form.transactionType, originalTransactionId, legacyTransactionId]);

    useEffect(() => {
        const transactionId = String(form.transactionId || '');
        if (form.transactionType !== 'existing'
            || !/^[0-9]{6}$/.test(transactionId)) {
            return undefined;
        }

        const draftPreview = targetCustomerId <= 0;
        if (draftPreview && verificationSubmissionId <= 0) {
            return undefined;
        }

        let isCurrentRequest = true;
        setTransactionLookup({
            value: transactionId,
            status: 'checking',
            message: '',
            data: null
        });

        const timer = window.setTimeout(async () => {
            try {
                const params = draftPreview
                    ? {
                        transaction_id: transactionId,
                        submission_id: verificationSubmissionId
                    }
                    : {
                        transaction_id: transactionId,
                        customer_id: targetCustomerId,
                        payment_id: existingPaymentId || undefined
                    };
                const endpoint = draftPreview
                    ? '/customers/payments/lookup_shared_transaction_preview.php'
                    : '/customers/payments/lookup_shared_transaction.php';
                const response = await api.get(endpoint, {
                    params,
                    skipGlobalError: true
                });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to load this transaction.');
                }
                const transaction = response.data?.data || {};
                if (isCurrentRequest) {
                    setTransactionLookup({
                        value: transactionId,
                        status: 'available',
                        message: '',
                        data: transaction
                    });
                    setForm((previous) => previous.transactionType === 'existing'
                        && previous.transactionId === transactionId
                        ? {
                            ...previous,
                            paymentMode: transaction.payment_mode || previous.paymentMode,
                            originalTransactionAmount: String(transaction.original_amount ?? ''),
                            allocationAmount: Number(transaction.current_allocation || 0) > 0
                                ? String(transaction.current_allocation)
                                : previous.allocationAmount
                        }
                        : previous);
                }
            } catch (lookupError) {
                console.error('Shared transaction lookup error:', lookupError);
                if (isCurrentRequest) {
                    setTransactionLookup({
                        value: transactionId,
                        status: 'error',
                        message: lookupError.response?.data?.message
                            || lookupError.message
                            || 'Unable to load this transaction.',
                        data: null
                    });
                }
            }
        }, 250);

        return () => {
            isCurrentRequest = false;
            window.clearTimeout(timer);
        };
    }, [
        form.transactionId,
        form.transactionType,
        targetCustomerId,
        existingPaymentId,
        verificationSubmissionId
    ]);

    useEffect(() => {
        if (!form.totalSaleAmount) {
            return;
        }

        const savedSaleAmount = Number(
            form.totalSaleAmount
        );

        setSaleAmounts((previous) => {
            const exists = previous.some(
                (item) =>
                    Number(item.sale_amount) ===
                    savedSaleAmount
            );

            if (exists) {
                return previous;
            }

            return [
                ...previous,
                {
                    id: `saved-${savedSaleAmount}`,
                    sale_amount: savedSaleAmount,
                    status: 'Inactive'
                }
            ].sort(
                (a, b) =>
                    Number(a.sale_amount) -
                    Number(b.sale_amount)
            );
        });
    }, [form.totalSaleAmount]);

    const handleChange = (event) => {
        const { name, value } = event.target;

        let updatedValue = value;

        if (name === 'transactionType') {
            setLegacyTransactionId(value === 'legacy' && legacyTransactionId);
            setTransactionIdCheck({
                value: '',
                status: 'idle',
                message: ''
            });
            setTransactionLookup({
                value: '',
                status: 'idle',
                message: '',
                data: null
            });
            setForm((previous) => ({
                ...previous,
                transactionType: value,
                originalTransactionAmount: value === 'legacy' ? previous.originalTransactionAmount : '',
                allocationAmount: value === 'legacy' ? previous.allocationAmount : ''
            }));
            setError('');
            setSuccess('');
            return;
        }

        if (name === 'transactionId') {
            updatedValue = value
                .replace(/\D/g, '')
                .slice(0, 6);
            setTransactionIdCheck({
                value: updatedValue,
                status: 'idle',
                message: ''
            });
            setTransactionLookup({
                value: '',
                status: 'idle',
                message: '',
                data: null
            });
            if (updatedValue !== originalTransactionId) {
                setLegacyTransactionId(false);
            }
        }

        setForm((previous) => {
            if (name === 'transactionId') {
                const transactionChanged = updatedValue !== previous.transactionId;
                return {
                    ...previous,
                    transactionId: updatedValue,
                    transactionType: previous.transactionType === 'legacy' && transactionChanged
                        ? 'new'
                        : previous.transactionType,
                    originalTransactionAmount: transactionChanged ? '' : previous.originalTransactionAmount,
                    allocationAmount: transactionChanged ? '' : previous.allocationAmount
                };
            }
            return {
                ...previous,
                [name]: updatedValue
            };
        });

        setError('');
        setSuccess('');
    };

    const validateForm = () => {
        if (paymentErrors.totalSaleAmount) return paymentErrors.totalSaleAmount;

        const amount = Number(form.totalSaleAmount);

        if (!Number.isFinite(amount) || amount <= 0) {
            return 'Invalid Total Sale Amount.';
        }

        if (paymentErrors.transactionId) return paymentErrors.transactionId;
        if (transactionIdCheckPending) return 'Please wait while the transaction ID is checked.';
        if (form.transactionType === 'existing' && !form.transactionId) {
            return 'Enter the transaction ID to load an existing transaction.';
        }
        if (form.transactionType === 'existing'
            && form.transactionId
            && targetCustomerId <= 0
            && verificationSubmissionId <= 0) {
            return 'Save the customer details as a draft before looking up an existing transaction.';
        }
        if (transactionLookupPending) return 'Please wait while the existing transaction is loaded.';
        if (form.transactionType === 'existing' && form.transactionId && !currentTransactionDetails) {
            return transactionLookup.message || 'Load a valid existing transaction before saving.';
        }

        /*
         * Transaction ID without Payment Mode
         * is always invalid.
         */

        /*
         * Cash does NOT require Transaction ID.
         */
        if (paymentErrors.paymentMode) return paymentErrors.paymentMode;
        if (allocationErrors.originalAmount) return allocationErrors.originalAmount;
        if (allocationErrors.allocationAmount) return allocationErrors.allocationAmount;

        return '';
    };

    const buildStep4Data = () => ({
        totalSaleAmount: form.totalSaleAmount,
        transactionType: form.transactionType,
        transactionId: form.transactionId,
        paymentMode: form.paymentMode,
        originalTransactionAmount: form.transactionType === 'existing'
            ? currentTransactionDetails?.original_amount ?? form.originalTransactionAmount
            : form.originalTransactionAmount,
        allocationAmount: form.allocationAmount,
        paymentId: existingPaymentId || null
    });

    const saveStep4ToSession = () => {
        try {
            const existing = JSON.parse(
                sessionStorage.getItem(storageKey) || '{}'
            );

            const nextSession = {
                ...existing,
                customer_id: Number(customerId),
                step4: buildStep4Data()
            };
            sessionStorage.setItem(
                storageKey,
                JSON.stringify(nextSession)
            );
            return nextSession;
        } catch (err) {
            console.error(
                'Session storage error:',
                err
            );
        }
    };

    const performSavePaymentPart1 = async (goToPart2) => {
        try {
            setSaving(true);

            const stored = await ensureCustomerSubmissionData(
                JSON.parse(sessionStorage.getItem(storageKey) || '{}'),
                customerId
            );

            const step4 = buildStep4Data();
            const nextSession = {
                ...stored,
                customer_id: Number(customerId),
                step4
            };
            const existingCustomerId = Number(stored.existing_customer_id || customerId) > 0
                ? Number(stored.existing_customer_id || customerId)
                : 0;
            const draftId = await saveCustomerDraft(
                stored.draft_id,
                existingCustomerId,
                nextSession
            );
            setVerificationSubmissionId(draftId);
            const persistedSession = {
                ...nextSession,
                draft_id: draftId,
                existing_customer_id: existingCustomerId || null
            };
            sessionStorage.setItem(storageKey, JSON.stringify(persistedSession));

            /*
             * No Payment Mode:
             *
             * Sale Amount only
             * -> Pending payment status
             * -> Submit new customers for Admin verification
             */
            if (!goToPart2) {
                const submission = buildCustomerSubmission(persistedSession);
                if (existingCustomerId > 0 && stored.source !== 'customer_vehicle_addition') {
                    const committed = await commitCustomerSubmission(submission, draftId);
                    await api.post('/customers/verification/finish.php', {
                        submission_id: draftId,
                        customer_id: committed.customerId,
                        vehicle_id: committed.vehicleId,
                        payment_id: committed.paymentId
                    });
                    sessionStorage.removeItem(storageKey);
                    setSuccess('Payment saved as Pending.');
                } else {
                    const response = await api.post('/customers/verification/submit.php', {
                        submission_id: draftId,
                        submission_data: submission
                    });
                    if (!response.data?.success) {
                        throw new Error(response.data?.message || 'Failed to submit customer for Admin verification.');
                    }
                    sessionStorage.setItem(storageKey, JSON.stringify({
                        ...persistedSession,
                        verification_status: 'Pending Verification'
                    }));
                    setSuccess('Customer submitted successfully for Admin verification.');
                }

                setTimeout(() => {
                    navigate(
                        '/customer-management/details'
                    );
                }, 300);

                return;
            }

            /*
             * Cash:
             * Transaction ID is optional.
             *
             * UPI / Card / Bank Transfer:
             * Transaction ID already validated.
             *
             * All of them go to Part 2.
             */
            setSuccess(
                isCashPayment
                    ? 'Cash payment selected. Continue to Payment Details.'
                    : 'Payment details saved. Continue to Payment Details.'
            );

            setTimeout(() => {
                navigate(
                    `/customer-management/details/payment-details/${customerId}`
                );
            }, 300);
        } catch (err) {
            console.error(
                'Payment part 1 save error:',
                err
            );

            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Failed to save payment details.'
            );
        } finally {
            setSaving(false);
        }
    };

    const handleSaveAndNext = async (event) => {
        event.preventDefault();
        setShowValidation(true);

        setError('');
        setSuccess('');

        if (!customerId) {
            triggerError('Customer ID is missing.');
            return;
        }

        if (!hasEditPermission) {
            triggerError(
                isEditMode
                    ? 'You do not have permission to edit customers.'
                    : 'You do not have permission to add customers.'
            );
            return;
        }

        const validationError = validateForm();

        if (validationError) {
            triggerError(validationError);
            return;
        }

        if (!shouldGoToPart2) {
            setShowPendingSaveModal(true);
            return;
        }

        await performSavePaymentPart1(true);
    };

    const handlePendingSaveOk = async () => {
        setShowPendingSaveModal(false);
        await performSavePaymentPart1(false);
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

        setForm(initialForm);
        setOriginalTransactionId('');
        setLegacyTransactionId(false);
        setTransactionIdCheck({
            value: '',
            status: 'idle',
            message: ''
        });
        setTransactionLookup({
            value: '',
            status: 'idle',
            message: '',
            data: null
        });
        setError('');
        setSuccess('');

        try {
            const existing = JSON.parse(
                sessionStorage.getItem(storageKey) || '{}'
            );

            delete existing.step4;

            sessionStorage.setItem(
                storageKey,
                JSON.stringify(existing)
            );
        } catch (err) {
            console.error(
                'Reset session error:',
                err
            );
        }
    };

    const handleBack = () => {
        saveStep4ToSession();

        navigate(
            `/customer-management/details/installation/${customerId}`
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
                        Add initial payment information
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
                        gap: '7px',
                        flexShrink: 0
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
                        className="customer-step active"
                        style={{ cursor: customerId ? 'pointer' : 'default' }}
                        onClick={() => {
                            if (customerId) {
                                navigate(`/customer-management/details/payment/${customerId}`);
                            }
                        }}
                    >
                        <div className="step-circle">4</div>
                        <span>Payment</span>
                    </div>

                    <div className="step-line" />

                    <div
                        className="customer-step disabled"
                        style={{ cursor: customerId ? 'pointer' : 'default' }}
                        onClick={() => {
                            if (customerId) {
                                /*
                                 * Gate: Payment Mode must be selected.
                                 * For non-Cash modes, Transaction ID is also required.
                                 * Uses the same rules as paymentErrors.
                                 */
                                const hasMode = Boolean(form.paymentMode);
                                const needsTxn = hasMode && form.paymentMode !== 'Cash' && !form.transactionId;
                                const txnInvalid = form.transactionId && !/^\d{6}$/.test(form.transactionId);

                                if (!hasMode || needsTxn || txnInvalid || paymentErrors.transactionId || transactionIdCheckPending) {
                                    setShowStep5BlockedModal(true);
                                    return;
                                }

                                navigate(`/customer-management/details/payment-details/${customerId}`);
                            }
                        }}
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

            <div className="card">

                <div className="customer-section-title">
                    <Wallet size={20} />
                    <h3>Payment Details - Part 1</h3>
                </div>

                <form onSubmit={handleSaveAndNext}>

                    <div className="customer-vehicle-grid">

                        <div className="form-group">
                            <label className="form-label">
                                Total Sale Amount
                                <span className="required">*</span>
                            </label>

                            <select
                                name="totalSaleAmount"
                                value={form.totalSaleAmount}
                                onChange={handleChange}
                                className="form-control"
                                disabled={loading || saving}
                            >
                                <option value="">
                                    {loading
                                        ? 'Loading sale amounts...'
                                        : 'Select Sale Amount'}
                                </option>

                                {saleAmounts.map((item) => (
                                    <option
                                        key={item.id}
                                        value={item.sale_amount}
                                    >
                                        ₹
                                        {Number(
                                            item.sale_amount
                                        ).toLocaleString('en-IN')}
                                    </option>
                                ))}
                            </select>
                            {paymentErrors.totalSaleAmount && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {paymentErrors.totalSaleAmount}</small>}
                        </div>

                        <div className="form-group">
                            <label className="form-label">
                                Transaction Type
                                <span className="required">*</span>
                            </label>

                            <select
                                name="transactionType"
                                value={form.transactionType}
                                onChange={handleChange}
                                className="form-control"
                                disabled={saving}
                            >
                                <option value="new">New Transaction</option>
                                <option value="existing">Existing Transaction</option>
                                {form.transactionType === 'legacy' && legacyTransactionId && (
                                    <option value="legacy">Saved Legacy Transaction (not shareable)</option>
                                )}
                            </select>
                        </div>

                        <div className="form-group">
                            <label className="form-label">
                                Transaction ID
                            </label>

                            <input
                                type="text"
                                name="transactionId"
                                value={form.transactionId}
                                onChange={handleChange}
                                className="form-control"
                                placeholder={form.transactionType === 'existing'
                                    ? 'Enter existing 6 digit transaction ID'
                                    : 'Enter 6 digit transaction ID'}
                                maxLength={6}
                                inputMode="numeric"
                                pattern="[0-9]{6}"
                                disabled={saving}
                            />
                            {transactionIdCheckRequired &&
                                transactionIdCheckIsCurrent &&
                                transactionIdCheckPending && (
                                    <small style={{ color: '#64748b', display: 'block', marginTop: '4px' }}>
                                        Checking transaction ID...
                                    </small>
                                )}
                            {form.transactionType === 'existing'
                                && transactionLookupIsCurrent
                                && transactionLookup.status === 'checking' && (
                                <small style={{ color: '#64748b', display: 'block', marginTop: '4px' }}>
                                    Loading existing transaction...
                                </small>
                            )}
                            {form.transactionType === 'existing'
                                && transactionLookupIsCurrent
                                && transactionLookup.status === 'error' && (
                                <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>
                                    {transactionLookup.message}
                                </small>
                            )}
                            {form.transactionType === 'existing'
                                && targetCustomerId <= 0
                                && verificationSubmissionId <= 0 && (
                                <small style={{ color: '#64748b', display: 'block', marginTop: '4px' }}>
                                    Save the customer details as a draft before looking up an existing transaction.
                                </small>
                            )}
                            {paymentErrors.transactionId && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {paymentErrors.transactionId}</small>}
                        </div>

                        <div className="form-group">
                            <label className="form-label">
                                Payment Mode
                            </label>

                            <select
                                name="paymentMode"
                                value={form.paymentMode}
                                onChange={handleChange}
                                className="form-control"
                                disabled={saving || Boolean(currentTransactionDetails)}
                            >
                                <option value="">
                                    Select Payment Mode
                                </option>

                                {paymentModeOptions.map(
                                    (item) => (
                                        <option
                                            key={item}
                                            value={item}
                                        >
                                            {item}
                                        </option>
                                    )
                                )}
                            </select>
                            {paymentErrors.paymentMode && <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>✕ {paymentErrors.paymentMode}</small>}
                        </div>

                        {form.transactionType === 'new' && form.transactionId && (
                            <>
                                <div className="form-group">
                                    <label className="form-label">
                                        Original Transaction Amount
                                        <span className="required">*</span>
                                    </label>
                                    <input
                                        type="number"
                                        name="originalTransactionAmount"
                                        value={form.originalTransactionAmount}
                                        onChange={handleChange}
                                        className="form-control"
                                        min="0.01"
                                        step="0.01"
                                        disabled={saving}
                                    />
                                    {showValidation && allocationErrors.originalAmount && (
                                        <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>
                                            {allocationErrors.originalAmount}
                                        </small>
                                    )}
                                </div>

                                <div className="form-group">
                                    <label className="form-label">
                                        Amount Allocated to This Vehicle
                                        <span className="required">*</span>
                                    </label>
                                    <input
                                        type="number"
                                        name="allocationAmount"
                                        value={form.allocationAmount}
                                        onChange={handleChange}
                                        className="form-control"
                                        min="0.01"
                                        step="0.01"
                                        disabled={saving}
                                    />
                                    {showValidation && allocationErrors.allocationAmount && (
                                        <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>
                                            {allocationErrors.allocationAmount}
                                        </small>
                                    )}
                                    {Number(form.originalTransactionAmount) > 0
                                        && Number(form.allocationAmount) > 0 && (
                                        <small style={{ color: '#475569', display: 'block', marginTop: '4px' }}>
                                            Remaining after this allocation: ₹
                                            {Math.max(
                                                0,
                                                Number(form.originalTransactionAmount) - Number(form.allocationAmount)
                                            ).toLocaleString('en-IN')}
                                        </small>
                                    )}
                                </div>
                            </>
                        )}

                        {form.transactionType === 'existing' && currentTransactionDetails && (
                            <>
                                {currentTransactionDetails.ownership_pending && (
                                    <div
                                        className="alert alert-warning"
                                        style={{ gridColumn: '1 / -1', marginBottom: 0 }}
                                    >
                                        This is a preview only. The transaction can be allocated after the customer record is created and ownership is verified.
                                    </div>
                                )}
                                <div className="form-group">
                                    <label className="form-label">Original Transaction Amount</label>
                                    <input
                                        type="text"
                                        value={`₹${Number(currentTransactionDetails.original_amount || 0).toLocaleString('en-IN')}`}
                                        className="form-control"
                                        readOnly
                                    />
                                </div>
                                <div className="form-group">
                                    <label className="form-label">Already Allocated Across All Customers</label>
                                    <input
                                        type="text"
                                        value={`₹${Number(currentTransactionDetails.already_allocated || 0).toLocaleString('en-IN')}`}
                                        className="form-control"
                                        readOnly
                                    />
                                </div>
                                <div className="form-group">
                                    <label className="form-label">Available Transaction Balance</label>
                                    <input
                                        type="text"
                                        value={`₹${Number(currentTransactionDetails.available_balance || 0).toLocaleString('en-IN')}`}
                                        className="form-control"
                                        readOnly
                                    />
                                    {Number(currentTransactionDetails.available_balance || 0) <= 0 && (
                                        <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>
                                            Insufficient transaction balance: no amount remains to allocate.
                                        </small>
                                    )}
                                </div>
                                <div className="form-group">
                                    <label className="form-label">
                                        Amount Allocated to This Vehicle
                                        <span className="required">*</span>
                                    </label>
                                    <input
                                        type="number"
                                        name="allocationAmount"
                                        value={form.allocationAmount}
                                        onChange={handleChange}
                                        className="form-control"
                                        min="0.01"
                                        step="0.01"
                                        disabled={saving}
                                    />
                                    {showValidation && allocationErrors.allocationAmount && (
                                        <small style={{ color: '#dc2626', display: 'block', marginTop: '4px' }}>
                                            {allocationErrors.allocationAmount}
                                        </small>
                                    )}
                                    {Number(currentTransactionDetails.current_allocation || 0) > 0 && (
                                        <small style={{ color: '#475569', display: 'block', marginTop: '4px' }}>
                                            Current vehicle allocation: ₹
                                            {Number(currentTransactionDetails.current_allocation).toLocaleString('en-IN')}
                                        </small>
                                    )}
                                </div>
                            </>
                        )}

                        {isLegacyTransaction && (
                            <div
                                className="alert alert-warning"
                                style={{ gridColumn: '1 / -1', marginBottom: 0 }}
                            >
                                This saved transaction predates shared allocations and remains linked to this vehicle only.
                                Keep it unchanged, or select New Transaction to enter a new transaction record.
                            </div>
                        )}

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
                                loading ||
                                !hasEditPermission ||
                                Object.values(paymentErrors).some(Boolean)
                            }
                        >
                            {saving
                                ? 'Saving...'
                                : shouldGoToPart2
                                    ? (
                                        isEditMode
                                            ? 'Update & Next'
                                            : 'Save & Next'
                                    )
                                    : (
                                        isEditMode
                                            ? 'Update'
                                            : 'Save'
                                    )}

                            {!saving && shouldGoToPart2 && (
                                <ArrowRight size={16} />
                            )}
                        </button>

                    </div>

                </form>
            </div>

            {/* Step 5 navigation blocked modal */}
            {showStep5BlockedModal && (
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
                        <p
                            style={{
                                color: '#1e293b',
                                marginBottom: '24px',
                                fontSize: '15px',
                                lineHeight: '1.5',
                                fontWeight: '500'
                            }}
                        >
                            Transaction ID or Payment Mode must be selected to navigate to Payment Details.
                        </p>
                        <button
                            type="button"
                            className="btn btn-primary"
                            onClick={() => setShowStep5BlockedModal(false)}
                        >
                            OK
                        </button>
                    </div>
                </div>
            )}

            {/* Pending Payment Confirmation Modal */}
            {showPendingSaveModal && (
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
                            Payment Pending
                        </div>
                        <p
                            style={{
                                color: '#64748b',
                                marginBottom: '28px',
                                fontSize: '15px',
                                lineHeight: '1.5'
                            }}
                        >
                            This user is saved as payment pending.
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
                                onClick={() => setShowPendingSaveModal(false)}
                                disabled={saving}
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                className="btn btn-primary"
                                onClick={handlePendingSaveOk}
                                disabled={saving}
                            >
                                {saving ? 'Saving...' : 'OK'}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {confirmationDialog}
        </div>
    );
};

export default PaymentDetailsPart1Page;