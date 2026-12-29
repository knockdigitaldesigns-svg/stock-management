import { useCallback, useEffect, useState } from 'react';
import { Clock3, FileCheck2, RefreshCw } from 'lucide-react';
import api from '../../services/api';
import { formatDate } from '../../utils/date';
import { useConfirmation } from '../../components/Modal/useConfirmation';
import { useAuth } from '../../context/AuthContext';
import FollowupModal from './FollowupModal';
import './ClosureWorkflowPages.css';

const RejectedVehiclesPage = () => {
    const { hasPermission } = useAuth();
    const { confirm, confirmationDialog } = useConfirmation();
    const [installations, setInstallations] = useState([]);
    const [selectedLead, setSelectedLead] = useState(null);
    const [loading, setLoading] = useState(true);
    const [savingKey, setSavingKey] = useState('');
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');

    const loadRejectedVehicles = useCallback(async () => {
        try {
            const response = await api.get('/crm_closures/rejected_vehicle_followups.php');
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to load rejected vehicles.');
                return;
            }
            const nextInstallations = response.data.data?.installations || [];
            setInstallations(nextInstallations);
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to load rejected vehicles.');
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        loadRejectedVehicles();
    }, [loadRejectedVehicles]);

    const convertVehicle = async (item) => {
        const key = `${item.closure_id}-${item.device_sequence}`;
        const confirmed = await confirm({
            title: 'Convert Rejected Vehicle',
            message: `Send only ${item.customer_name || item.lead_name}'s vehicle ${item.vehicle_number || 'without a vehicle number'} to Form Approval? Other vehicles in this installation will remain unchanged.`,
            confirmLabel: 'Convert Vehicle',
            confirmClassName: 'btn-primary'
        });
        if (!confirmed) return;

        setSavingKey(key);
        setError('');
        setMessage('');
        try {
            const response = await api.post('/crm_closures/convert_rejected_vehicle.php', {
                closure_id: Number(item.closure_id),
                device_sequence: Number(item.device_sequence)
            });
            if (!response.data?.success) {
                setError(response.data?.message || 'Unable to convert rejected vehicle.');
                return;
            }
            setMessage(response.data.message || 'Vehicle sent to Form Approval.');
            await loadRejectedVehicles();
        } catch (err) {
            setError(err.response?.data?.message || 'Unable to convert rejected vehicle.');
        } finally {
            setSavingKey('');
        }
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Reject List</h2>
                    <p className="page-subtitle">Follow up with your rejected vehicles, then convert each one back to Form Approval.</p>
                </div>
                <button
                    type="button"
                    className="btn btn-outline"
                    onClick={() => {
                        setLoading(true);
                        setError('');
                        loadRejectedVehicles();
                    }}
                    disabled={loading || savingKey !== ''}
                >
                    <RefreshCw size={16} /> Refresh
                </button>
            </div>
            {message && <div className="alert alert-success" role="status">{message}</div>}
            {error && <div className="alert alert-danger" role="alert">{error}</div>}
            <section className="card closure-workflow-card">
                <div className="table-container">
                    <table className="table closure-workflow-table">
                        <thead>
                            <tr>
                                <th>Customer / Lead</th>
                                <th>Rejected Vehicle</th>
                                <th>Technician Note</th>
                                <th>Follow-up Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan="5">Loading rejected vehicles...</td></tr>
                            ) : installations.length === 0 ? (
                                <tr><td colSpan="5">No technician-rejected vehicles need follow-up.</td></tr>
                            ) : installations.map((item) => {
                                const key = `${item.closure_id}-${item.device_sequence}`;
                                const hasFollowup = Boolean(item.lead_followup_completed_at);
                                return (
                                    <tr key={key}>
                                        <td data-label="Customer / Lead">
                                            {item.customer_name || item.username || '—'}
                                            <small style={{ display: 'block' }}>{item.lead_name} · {item.lead_mobile}</small>
                                        </td>
                                        <td data-label="Rejected Vehicle">
                                            {item.vehicle_number || item.closure_vehicle_number || 'Vehicle number not entered'}
                                            <small style={{ display: 'block' }}>
                                                Vehicle {item.device_sequence} · {item.vehicle_type} · {item.device_type}
                                            </small>
                                        </td>
                                        <td data-label="Technician Note">{item.technician_rejection_note || 'No note provided.'}</td>
                                        <td data-label="Follow-up Status">
                                            {hasFollowup
                                                ? `Recorded ${formatDate(item.lead_followup_completed_at)}`
                                                : `Follow-up required · Rejected ${formatDate(item.technician_rejected_at)}`}
                                        </td>
                                        <td data-label="Action">
                                            <div className="closure-approval-actions">
                                                {!hasFollowup && (
                                                    <button
                                                        type="button"
                                                        className="btn btn-outline"
                                                        disabled={savingKey !== '' || !hasPermission('crm_followups.add')}
                                                        onClick={() => setSelectedLead({
                                                            id: Number(item.lead_id),
                                                            lead_name: item.lead_name
                                                        })}
                                                    >
                                                        <Clock3 size={15} /> Record Follow-up
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    className="btn btn-primary"
                                                    disabled={savingKey !== '' || !hasFollowup}
                                                    onClick={() => convertVehicle(item)}
                                                >
                                                    <FileCheck2 size={15} />
                                                    Convert to Form Approval
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </section>
            {confirmationDialog}
            {selectedLead && (
                <FollowupModal
                    lead={selectedLead}
                    mode="record"
                    onClose={() => setSelectedLead(null)}
                    onSaved={(savedMessage) => {
                        setSelectedLead(null);
                        setMessage(savedMessage);
                        loadRejectedVehicles();
                    }}
                />
            )}
        </div>
    );
};

export default RejectedVehiclesPage;
