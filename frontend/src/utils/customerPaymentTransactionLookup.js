import api from '../services/api';

export const lookupSharedPaymentTransaction = async ({
    transactionId,
    customerId,
    paymentId,
    submissionId
}) => {
    const isDraftPreview = Number(submissionId || 0) > 0;
    const response = await api.get(
        isDraftPreview
            ? '/customers/payments/lookup_shared_transaction_preview.php'
            : '/customers/payments/lookup_shared_transaction.php',
        {
            params: isDraftPreview
                ? {
                    transaction_id: transactionId,
                    submission_id: Number(submissionId)
                }
                : {
                    transaction_id: transactionId,
                    customer_id: Number(customerId),
                    payment_id: Number(paymentId || 0)
                }
        }
    );
    if (!response.data?.success) {
        throw new Error(response.data?.message || 'Unable to load this transaction.');
    }
    return response.data.data || {};
};
