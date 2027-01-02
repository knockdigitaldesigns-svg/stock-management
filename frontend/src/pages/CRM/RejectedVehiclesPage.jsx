import { useCallback, useEffect, useState } from 'react';
import { Clock3, FileCheck2, RefreshCw } from 'lucide-react';
import { useLocation, useNavigate } from 'react-router-dom';
import api from '../../services/api';
import { formatDate } from '../../utils/date';
import { useAuth } from '../../context/AuthContext';
import FollowupModal from './FollowupModal';
import './ClosureWorkflowPages.css';

const RejectedVehiclesPage = () => {
    const { hasPermission } = useAuth();
    const location = useLocation();
    const navigate = useNavigate();
    const [installations, setInstallations] = useState([]);
    const [selectedLead, setSelectedLead] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [message, setMessage] = useState(() => location.state?.message || '');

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

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Reject List</h2>
                    <p className="page-subtitle">Record a follow-up, correct the rejected vehicle, then resubmit it to Form Approval.</p>
                </div>
                <button
                    type="button"
                    className="btn btn-outline"
                    onClick={() => {
                        setLoading(true);
                        setError('');
                        loadRejectedVehicles();
                    }}
                    disabled={loading}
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
                                                        disabled={!hasPermission('crm_followups.add')}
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
                                                    disabled={!hasFollowup || !hasPermission('crm_closures.add')}
                                                    onClick={() => navigate('/crm/lead-converter', {
                                                        state: {
                                                            rejectedVehicle: {
                                                                closureId: Number(item.closure_id),
                                                                deviceSequence: Number(item.device_sequence)
                                                            }
                                                        }
                                                    })}
                                                >
                                                    <FileCheck2 size={15} />
                                                    Edit & Resubmit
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
