import { useState } from 'react';
import api from '../../services/api';

const TransactionIdLookupPage = () => {
    const [transactionId, setTransactionId] = useState('');
    const [result, setResult] = useState(null);
    const [error, setError] = useState('');
    const [loading, setLoading] = useState(false);

    const lookupTransactionId = async (event) => {
        event.preventDefault();
        setError('');
        setResult(null);

        if (!/^\d{6}$/.test(transactionId)) {
            setError('Enter a 6-digit transaction ID.');
            return;
        }

        setLoading(true);
        try {
            const response = await api.get('/customers/payments/lookup_transaction_id.php', {
                params: { transaction_id: transactionId }
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to look up this transaction ID.');
            }
            setResult(response.data.data);
        } catch (lookupError) {
            setError(
                lookupError.response?.data?.message ||
                lookupError.message ||
                'Unable to look up this transaction ID.'
            );
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h1>Transaction ID Lookup</h1>
                    <p>Find which payment record is using a transaction ID.</p>
                </div>
            </div>

            <section className="card" style={{ maxWidth: '720px', padding: '1.25rem' }}>
                <form onSubmit={lookupTransactionId}>
                    <div className="form-group">
                        <label className="form-label" htmlFor="transaction-id-lookup">
                            Transaction ID
                        </label>
                        <div style={{ display: 'flex', gap: '0.75rem', flexWrap: 'wrap' }}>
                            <input
                                id="transaction-id-lookup"
                                className="form-control"
                                style={{ flex: '1 1 220px' }}
                                inputMode="numeric"
                                autoComplete="off"
                                maxLength={6}
                                value={transactionId}
                                onChange={(event) => {
                                    setTransactionId(event.target.value.replace(/\D/g, '').slice(0, 6));
                                    setResult(null);
                                    setError('');
                                }}
                                placeholder="Enter 6 digits"
                                aria-describedby="transaction-id-help"
                            />
                            <button
                                className="btn btn-primary"
                                type="submit"
                                disabled={loading || transactionId.length !== 6}
                            >
                                {loading ? 'Searching...' : 'Search'}
                            </button>
                        </div>
                        <small id="transaction-id-help">Searches registered payments and pending customer installments. Original amount and remaining balance appear when available.</small>
                    </div>
                </form>

                {error && <div className="alert alert-danger" role="alert">{error}</div>}

                {result && !result.used && (
                    <div className="alert alert-success" role="status">
                        Transaction ID {result.transaction_id} is not recorded as used.
                    </div>
                )}

                {result?.used && (
                    <div aria-live="polite">
                        <div className="alert alert-warning">
                            Transaction ID {result.transaction_id} is already in use.
                        </div>
                        <div style={{ display: 'grid', gap: '0.75rem' }}>
                            {result.matches.map((match, index) => (
                                <article
                                    className="card"
                                    key={`${match.source_type}-${match.status}-${match.created_at}-${index}`}
                                    style={{ padding: '1rem' }}
                                >
                                    <h3 style={{ marginTop: 0 }}>{match.source_label}</h3>
                                    <dl style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(180px, 1fr))', gap: '0.75rem', margin: 0 }}>
                                        {!match.customer_usages?.length && (
                                            <div>
                                                <dt>{match.subject_type || 'Customer / Owner'}</dt>
                                                <dd>{match.subject_name || 'Name not available'}</dd>
                                            </div>
                                        )}
                                        {match.amount !== undefined && (
                                            <div>
                                                <dt>Amount</dt>
                                                <dd>₹{Number(match.amount).toFixed(2)}</dd>
                                            </div>
                                        )}
                                        {match.original_amount !== undefined && (
                                            <div>
                                                <dt>Original Amount</dt>
                                                <dd>₹{Number(match.original_amount).toFixed(2)}</dd>
                                            </div>
                                        )}
                                        {match.remaining_balance !== undefined && (
                                            <div>
                                                <dt>Remaining Balance</dt>
                                                <dd>₹{Number(match.remaining_balance).toFixed(2)}</dd>
                                            </div>
                                        )}
                                        <div>
                                            <dt>Status</dt>
                                            <dd>{match.status}</dd>
                                        </div>
                                        <div>
                                            <dt>Recorded At</dt>
                                            <dd>{match.created_at || 'Not available'}</dd>
                                        </div>
                                    </dl>
                                    {match.customer_usages?.length > 0 && (
                                        <section style={{ marginTop: '1rem' }}>
                                            <h4 style={{ margin: '0 0 0.75rem' }}>Customer Usage Details</h4>
                                            <div style={{ display: 'grid', gap: '0.75rem' }}>
                                                {match.customer_usages.map((usage, usageIndex) => (
                                                    <div
                                                        key={`${usage.usage_type}-${usage.payment_id}-${usageIndex}`}
                                                        style={{ border: '1px solid var(--border-color, #ddd)', borderRadius: '6px', padding: '0.75rem' }}
                                                    >
                                                        <strong>{usage.customer_name}</strong>
                                                        <div>
                                                            Vehicle: {usage.vehicle_no || 'Not available'}
                                                            {' · '}Payment ID: {usage.payment_id}
                                                            {' · '}Transaction amount: ₹{Number(usage.allocated_amount).toFixed(2)}
                                                        </div>
                                                        <div>
                                                            Allocation: {usage.allocation_status}
                                                            {usage.transaction_status && ` · Transaction: ${usage.transaction_status}`}
                                                            {usage.payment_status && ` · Payment: ${usage.payment_status}`}
                                                        </div>
                                                        <div>
                                                            {usage.payment_mode && `Mode: ${usage.payment_mode}`}
                                                            {usage.payment_date && ` · Date: ${usage.payment_date}`}
                                                            {usage.recorded_at && ` · Recorded: ${usage.recorded_at}`}
                                                        </div>
                                                        {(usage.payment_total_amount !== null || usage.payment_amount_paid !== null || usage.payment_amount_pending !== null) && (
                                                            <div>
                                                                Vehicle payment:
                                                                {usage.payment_total_amount !== null && ` Total ₹${Number(usage.payment_total_amount).toFixed(2)}`}
                                                                {usage.payment_amount_paid !== null && ` · Paid ₹${Number(usage.payment_amount_paid).toFixed(2)}`}
                                                                {usage.payment_amount_pending !== null && ` · Pending ₹${Number(usage.payment_amount_pending).toFixed(2)}`}
                                                            </div>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                        </section>
                                    )}
                                </article>
                            ))}
                        </div>
                    </div>
                )}
            </section>
        </div>
    );
};

export default TransactionIdLookupPage;
