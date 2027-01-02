import { useCallback, useEffect, useState } from 'react';
import { Eye, EyeOff, Trash2 } from 'lucide-react';
import api from '../../../services/api';
import Modal from '../../../components/Modal/Modal';
import DateInput from '../../../components/DateInput';
import PersonnelCredentialNotice from '../../../components/PersonnelCredentialNotice';
import { SOFTWARE_OPTIONS } from '../../../constants/software';
import { formatDate } from '../../../utils/date';
import { showGlobalError } from '../../../context/ErrorContext';
import { useAuth } from '../../../context/AuthContext';

const EditDealerModal = ({ dealer, onClose, onSuccess, onStockUpdated }) => {
    const { hasPermission } = useAuth();
    const canDeleteDealerAllocation = hasPermission('stock.delete_dealer_allocation');
    const getStatusLabel = (item) => {
        if (item?.is_used_for_customer || item?.is_used_for_et || item?.usage_type) {
            return item?.status_label || `Used for ${String(item.usage_type || 'Customer').replace(/^./, (letter) => letter.toUpperCase())}`;
        }
        return item?.sim_status || item?.status || item?.status_label || 'Allocated';
    };
    
    const initialSoftware = Array.isArray(dealer?.software_list) && dealer.software_list.length > 0
        ? dealer.software_list
        : (dealer?.software ? dealer.software.split(',').map(s => s.trim()).filter(Boolean) : []);

    const [formData, setFormData] = useState({
        dealer_name: dealer?.dealer_name || '',
        mobile_no: dealer?.mobile_no || '',
        alternate_mobile_no: dealer?.alternate_mobile_no || '',
        location: dealer?.location || '',
        delivery_address_line1: dealer?.delivery_address_line1 || '',
        delivery_address_line2: dealer?.delivery_address_line2 || '',
        delivery_city: dealer?.delivery_city || dealer?.location || '',
        delivery_district: dealer?.delivery_district || '',
        delivery_state: dealer?.delivery_state || '',
        delivery_pincode: dealer?.delivery_pincode || '',
        installation_service_areas: dealer?.installation_service_areas || '',
        enrolled_date: dealer?.enrolled_date || '',
        installation_status: dealer?.installation_status || 'Onsite',
        status: dealer?.status || 'active',
        threshold_amount: dealer?.threshold_amount ?? '',
        notes: dealer?.notes || '',
        software: initialSoftware
    });
    const [softwareOpen, setSoftwareOpen] = useState(false);
    const [loading, setLoading] = useState(false);
    const [accountLoading, setAccountLoading] = useState(false);
    const [error, setError] = useState('');
    const [accountPassword, setAccountPassword] = useState('');
    const [confirmAccountPassword, setConfirmAccountPassword] = useState('');
    const [showAccountPassword, setShowAccountPassword] = useState(false);
    const [showConfirmAccountPassword, setShowConfirmAccountPassword] = useState(false);
    const [credentials, setCredentials] = useState(null);
    const [allocatedStock, setAllocatedStock] = useState({ devices: [], sims: [] });
    const [stockSummary, setStockSummary] = useState({ total_device: 0, used_device: 0, available_device: 0, total_sim: 0, used_sim: 0, available_sim: 0 });
    const hasAvailableStock = (Number(stockSummary.available_device || 0) + Number(stockSummary.available_sim || 0)) > 0;
    const [stockLoading, setStockLoading] = useState(true);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [stockSuccess, setStockSuccess] = useState('');

    const triggerError = (msg) => {
        setError(msg);
        showGlobalError(msg);
    };

    const handleMobileChange = (e) => {
        const val = e.target.value.replace(/\D/g, '').slice(0, 10);
        setFormData(prev => ({ ...prev, mobile_no: val }));
    };

    const handleAlternateMobileChange = (e) => {
        const val = e.target.value.replace(/\D/g, '').slice(0, 10);
        setFormData(prev => ({ ...prev, alternate_mobile_no: val }));
    };

    const toggleSoftware = (opt) => {
        setFormData(prev => {
            const current = prev.software || [];
            const updated = current.includes(opt)
                ? current.filter(s => s !== opt)
                : [...current, opt];
            return { ...prev, software: updated };
        });
    };

    const fetchAllocatedStock = useCallback(async () => {
        const response = await api.get(`/stock/owner_details.php?owner_type=dealer&owner_id=${dealer?.id}`);
        if (!response.data.success) {
            throw new Error(response.data.message || 'Unable to load allocated stock.');
        }
        setAllocatedStock(response.data.data || { devices: [], sims: [] });
        if (response.data.data?.summary) {
            setStockSummary(response.data.data.summary);
        }
    }, [dealer?.id]);

    useEffect(() => {
        let active = true;
        fetchAllocatedStock()
            .catch(() => { if (active) triggerError('Unable to load allocated stock.'); })
            .finally(() => { if (active) setStockLoading(false); });
        return () => { active = false; };
    }, [fetchAllocatedStock]);

    const deleteDealerAllocation = async () => {
        if (!canDeleteDealerAllocation || !deleteTarget || !dealer?.id) return;
        setDeleting(true);
        setStockSuccess('');
        try {
            const response = await api.post('/stock/delete.php', {
                allocation_id: Number(deleteTarget.allocation_id),
                dealer_id: Number(dealer.id)
            });
            if (!response.data.success) {
                throw new Error(response.data.message || 'Unable to delete dealer allocation.');
            }
            setDeleteTarget(null);
            setStockSuccess(response.data.message || 'Dealer allocation deleted successfully.');
            await fetchAllocatedStock();
            onStockUpdated?.();
        } catch (deleteError) {
            triggerError(deleteError.response?.data?.message || deleteError.message || 'Unable to delete dealer allocation.');
        } finally {
            setDeleting(false);
        }
    };

    const handleSubmit = async (event) => {
        event.preventDefault();
        setError('');

        if (!formData.dealer_name || !formData.mobile_no || !formData.location
            || !formData.delivery_address_line1 || !formData.delivery_city
            || !formData.delivery_state || !formData.delivery_pincode
            || !formData.enrolled_date) {
            return triggerError('All required fields must be filled.');
        }

        if (formData.mobile_no.length !== 10) {
            return triggerError('Mobile number must contain exactly 10 digits.');
        }

        if (formData.alternate_mobile_no && formData.alternate_mobile_no.length !== 10) {
            return triggerError('Alternate mobile number must contain exactly 10 digits.');
        }
        if (!/^\d{6}$/.test(formData.delivery_pincode)) {
            return triggerError('Delivery Pincode must contain exactly 6 digits.');
        }

        if (formData.threshold_amount !== '' && formData.threshold_amount !== null && formData.threshold_amount !== undefined) {
            const num = Number(formData.threshold_amount);
            if (isNaN(num) || num < 0) {
                return triggerError('Threshold Amount must be a valid non-negative number.');
            }
        }

        setLoading(true);
        try {
            const payload = {
                id: dealer.id,
                ...formData,
                threshold_amount: formData.threshold_amount !== '' ? formData.threshold_amount : null
            };
            const response = await api.post('/dealers/update.php', payload);

            if (response.data.success) {
                onSuccess();
            } else {
                triggerError(response.data.message || 'Unable to update dealer.');
            }
        } catch (err) {
            triggerError(err.response?.data?.message || 'Unable to update dealer. Please try again.');
        } finally {
            setLoading(false);
        }
    };

    const createLoginAccount = async () => {
        setError('');
        if (accountPassword.length < 8) {
            return triggerError('Password must be at least 8 characters long.');
        }
        if (accountPassword !== confirmAccountPassword) {
            return triggerError('Passwords do not match.');
        }
        if (!/^[6-9][0-9]{9}$/.test(String(dealer?.mobile_no || ''))) {
            return triggerError('The saved dealer mobile number must be a valid 10-digit mobile number.');
        }

        setAccountLoading(true);
        try {
            const response = await api.post('/dealers/create.php', {
                link_existing_id: Number(dealer.id),
                password: accountPassword,
                confirm_password: confirmAccountPassword
            });
            if (!response.data.success) {
                throw new Error(response.data.message || 'Unable to create dealer login account.');
            }
            setCredentials({
                username: response.data.data?.user?.username || String(dealer.dealer_name || '').trim().replace(/\s+/g, '').toLowerCase(),
                role: response.data.data?.user?.role || 'Dealer',
                password: accountPassword
            });
        } catch (accountError) {
            triggerError(accountError.response?.data?.message || accountError.message || 'Unable to create dealer login account.');
        } finally {
            setAccountLoading(false);
        }
    };

    return (
        <>
            <Modal
                isOpen={Boolean(dealer)}
                onClose={credentials ? onSuccess : onClose}
                title={credentials ? 'Dealer Login Created' : 'Edit Dealer'}
                maxWidth="560px"
                footer={credentials ? null : (
                    <>
                        <button type="button" className="btn btn-outline" onClick={onClose} disabled={loading || accountLoading}>Cancel</button>
                        <button type="submit" form="edit-dealer-form" className="btn btn-primary" disabled={loading || accountLoading}>
                            {loading ? 'Saving...' : 'Save Changes'}
                        </button>
                    </>
                )}
            >
            {credentials ? (
                <PersonnelCredentialNotice credentials={credentials} onDone={onSuccess} />
            ) : (
            <form id="edit-dealer-form" onSubmit={handleSubmit}>
                {error && <div className="alert alert-danger" style={{ marginBottom: '1rem' }}>{error}</div>}

                <div className="form-group">
                    <label className="form-label">Dealer Name *</label>
                    <input type="text" className="form-control" value={formData.dealer_name} onChange={(e) => setFormData((prev) => ({ ...prev, dealer_name: e.target.value }))} required />
                </div>
                <div className="form-group">
                    <label className="form-label">Notes</label>
                    <textarea className="form-control" rows="3" placeholder="Enter notes..." value={formData.notes} onChange={(e) => setFormData((prev) => ({ ...prev, notes: e.target.value }))} />
                </div>

                <div className="form-group">
                    <label className="form-label">Mobile No * (10 digits)</label>
                    <input type="text" className="form-control" value={formData.mobile_no} onChange={handleMobileChange} maxLength={10} placeholder="Enter 10 digit mobile number" required />
                </div>

                <div className="form-group">
                    <label className="form-label">Alternate Mobile No</label>
                    <input type="text" className="form-control" value={formData.alternate_mobile_no} onChange={handleAlternateMobileChange} maxLength={10} placeholder="Enter 10 digit mobile number" />
                </div>

                <div className="form-group">
                    <label className="form-label">Location *</label>
                    <input type="text" className="form-control" value={formData.location} onChange={(e) => setFormData((prev) => ({ ...prev, location: e.target.value }))} required />
                </div>
                <div style={{ borderTop: '1px solid #e5e7eb', marginTop: '18px', paddingTop: '14px' }}>
                    <h4 style={{ marginBottom: '12px' }}>Delivery Address</h4>
                    <div className="form-group">
                        <label className="form-label">Address Line 1 *</label>
                        <input type="text" className="form-control" value={formData.delivery_address_line1} onChange={(e) => setFormData((prev) => ({ ...prev, delivery_address_line1: e.target.value }))} required />
                    </div>
                    <div className="form-group">
                        <label className="form-label">Address Line 2</label>
                        <input type="text" className="form-control" value={formData.delivery_address_line2} onChange={(e) => setFormData((prev) => ({ ...prev, delivery_address_line2: e.target.value }))} />
                    </div>
                    <div className="form-group">
                        <label className="form-label">City *</label>
                        <input type="text" className="form-control" value={formData.delivery_city} onChange={(e) => setFormData((prev) => ({ ...prev, delivery_city: e.target.value }))} required />
                    </div>
                    <div className="form-group">
                        <label className="form-label">District</label>
                        <input type="text" className="form-control" value={formData.delivery_district} onChange={(e) => setFormData((prev) => ({ ...prev, delivery_district: e.target.value }))} />
                    </div>
                    <div className="form-group">
                        <label className="form-label">State *</label>
                        <input type="text" className="form-control" value={formData.delivery_state} onChange={(e) => setFormData((prev) => ({ ...prev, delivery_state: e.target.value }))} required />
                    </div>
                    <div className="form-group">
                        <label className="form-label">Pincode *</label>
                        <input type="text" className="form-control" value={formData.delivery_pincode} onChange={(e) => setFormData((prev) => ({ ...prev, delivery_pincode: e.target.value.replace(/\D/g, '').slice(0, 6) }))} maxLength={6} required />
                    </div>
                </div>
                <div className="form-group">
                    <label className="form-label">Installation Service Areas</label>
                    <textarea className="form-control" rows="2" value={formData.installation_service_areas} onChange={(e) => setFormData((prev) => ({ ...prev, installation_service_areas: e.target.value }))} placeholder="Coimbatore, Pollachi, Mettupalayam" />
                    <small>Enter only cities/areas this dealer explicitly serves, separated by commas or new lines.</small>
                </div>

                <div className="form-group">
                    <label className="form-label">Enrolled Date *</label>
                    <DateInput className="form-control" value={formData.enrolled_date} onChange={(value) => setFormData((prev) => ({ ...prev, enrolled_date: value }))} required />
                </div>

                <div className="form-group">
                    <label className="form-label">Status *</label>
                    <select className="form-control" value={formData.status} onChange={(event) => setFormData((prev) => ({ ...prev, status: event.target.value }))} required>
                        <option value="active">Active</option>
                        <option value="inactive" disabled={hasAvailableStock}>Inactive</option>
                    </select>
                    {hasAvailableStock && formData.status === 'active' && (
                        <small style={{ color: '#dc2626', display: 'block', marginTop: 6 }}>
                            Dealer cannot be inactive while available devices or SIMs are assigned.
                        </small>
                    )}
                </div>

                <div className="form-group" style={{ position: 'relative' }}>
                    <label className="form-label">Software</label>
                    <div 
                        className="form-control" 
                        onClick={() => setSoftwareOpen(!softwareOpen)}
                        style={{ cursor: 'pointer', display: 'flex', justifyContent: 'space-between', alignItems: 'center', minHeight: '38px', userSelect: 'none' }}
                    >
                        <span style={{ color: (formData.software && formData.software.length > 0) ? 'inherit' : '#94a3b8' }}>
                            {(formData.software && formData.software.length > 0) ? formData.software.join(', ') : 'Select software'}
                        </span>
                        <span>{softwareOpen ? '▲' : '▼'}</span>
                    </div>
                    {softwareOpen && (
                        <div style={{
                            position: 'absolute',
                            top: '100%',
                            left: 0,
                            right: 0,
                            zIndex: 30,
                            background: '#fff',
                            border: '1px solid var(--border-color, #cbd5e1)',
                            borderRadius: '0.375rem',
                            boxShadow: '0 4px 12px rgba(0,0,0,0.15)',
                            maxHeight: '180px',
                            overflowY: 'auto',
                            padding: '0.5rem'
                        }}>
                            {SOFTWARE_OPTIONS.map((opt) => (
                                <label key={opt} style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', padding: '0.35rem 0.5rem', cursor: 'pointer', fontSize: '0.875rem' }}>
                                    <input
                                        type="checkbox"
                                        checked={(formData.software || []).includes(opt)}
                                        onChange={() => toggleSoftware(opt)}
                                    />
                                    {opt}
                                </label>
                            ))}
                        </div>
                    )}
                </div>

                <div className="form-group">
                    <label className="form-label">Installation Status *</label>
                    <select className="form-control" value={formData.installation_status} onChange={(e) => {
                        const val = e.target.value;
                        setFormData((prev) => ({
                            ...prev,
                            installation_status: val
                        }));
                    }} required>
                        <option value="Onsite">Onsite</option>
                        <option value="Offsite">Offsite</option>
                        <option value="Not Willing">Not Willing</option>
                    </select>
                </div>

                <div className="form-group">
                    <label className="form-label">Threshold Amount (₹)</label>
                    <input 
                        type="number" 
                        name="threshold_amount"
                        className="form-control"
                        placeholder="Enter threshold amount (e.g. 5000)"
                        value={formData.threshold_amount}
                        onChange={(e) => setFormData((prev) => ({ ...prev, threshold_amount: e.target.value }))}
                        min="0"
                        step="any"
                    />
                </div>

                <hr />
                <h4>Login Account</h4>
                {dealer?.user_id ? (
                    <p>This dealer is linked to login account #{dealer.user_id}. Ordinary profile updates do not change the linked account.</p>
                ) : (
                    <>
                        <p>Create a separate account using the saved employee name and mobile number. The Dealer role is assigned automatically.</p>
                        <div className="form-group">
                            <label className="form-label">Employee Name</label>
                            <input className="form-control" value={dealer?.dealer_name || ''} readOnly />
                        </div>
                        <div className="form-group">
                            <label className="form-label">Mobile Number</label>
                            <input className="form-control" value={dealer?.mobile_no || ''} readOnly />
                        </div>
                        <div className="form-group">
                            <label className="form-label">Generated Username</label>
                            <input className="form-control" value={String(dealer?.dealer_name || '').trim().replace(/\s+/g, '').toLowerCase()} readOnly />
                        </div>
                        <div className="form-group">
                            <label className="form-label">Password *</label>
                            <div style={{ display: 'flex', gap: '8px' }}>
                                <input type={showAccountPassword ? 'text' : 'password'} className="form-control" autoComplete="new-password" value={accountPassword} onChange={(event) => setAccountPassword(event.target.value)} />
                                <button type="button" className="btn btn-outline" aria-label={showAccountPassword ? 'Hide password' : 'Show password'} onClick={() => setShowAccountPassword((visible) => !visible)}>
                                    {showAccountPassword ? <EyeOff size={16} /> : <Eye size={16} />}
                                </button>
                            </div>
                        </div>
                        <div className="form-group">
                            <label className="form-label">Confirm Password *</label>
                            <div style={{ display: 'flex', gap: '8px' }}>
                                <input type={showConfirmAccountPassword ? 'text' : 'password'} className="form-control" autoComplete="new-password" value={confirmAccountPassword} onChange={(event) => setConfirmAccountPassword(event.target.value)} />
                                <button type="button" className="btn btn-outline" aria-label={showConfirmAccountPassword ? 'Hide confirmation password' : 'Show confirmation password'} onClick={() => setShowConfirmAccountPassword((visible) => !visible)}>
                                    {showConfirmAccountPassword ? <EyeOff size={16} /> : <Eye size={16} />}
                                </button>
                            </div>
                        </div>
                        <button type="button" className="btn btn-outline" onClick={createLoginAccount} disabled={loading || accountLoading}>
                            {accountLoading ? 'Creating Login...' : 'Create Login Account'}
                        </button>
                    </>
                )}

                <hr />
                <h4>Dealer Information</h4>
                <div className="form-group"><label className="form-label">Payment Status</label><input className="form-control" value={dealer?.total_amount > 0 ? dealer?.payment_status : 'No Payment Required'} readOnly /></div>
                <hr />
                <h4>Allocated Devices (Total: {stockSummary.total_device || 0}, Used: {stockSummary.used_device || 0}, Available: {stockSummary.available_device || 0})</h4>
                {stockSuccess && <div className="alert alert-success" role="status">{stockSuccess}</div>}
                {stockLoading ? <p>Loading allocated devices...</p> : allocatedStock.devices.length === 0 ? <p>No devices currently allocated.</p> : (
                    <div className="table-container">
                        <table>
                            <thead><tr><th>Device Model</th><th>IMEI No</th><th>Allocation Date</th><th>Software</th><th>Device Status</th>{canDeleteDealerAllocation && <th>Actions</th>}</tr></thead>
                            <tbody>{allocatedStock.devices.map((item) => (
                                <tr key={item.allocation_id || item.id}>
                                    <td>{item.model_name}</td>
                                    <td>{item.imei_no}</td>
                                    <td>{formatDate(item.allocation_date)}</td>
                                    <td>{item.software || '-'}</td>
                                    <td>{getStatusLabel(item)}</td>
                                    {canDeleteDealerAllocation && <td><button type="button" className="icon-btn delete" title="Delete device allocation" aria-label={`Delete device ${item.imei_no} allocation`} onClick={() => setDeleteTarget({ ...item, asset_type: 'device' })}><Trash2 size={16} /></button></td>}
                                </tr>
                            ))}</tbody>
                        </table>
                    </div>
                )}
                <h4>Allocated SIMs (Total: {stockSummary.total_sim || 0}, Used: {stockSummary.used_sim || 0}, Available: {stockSummary.available_sim || 0})</h4>
                {stockLoading ? <p>Loading allocated SIMs...</p> : allocatedStock.sims.length === 0 ? <p>No SIMs currently allocated.</p> : (
                    <div className="table-container">
                        <table>
                            <thead><tr><th>SIM No</th><th>SIM Type</th><th>Allocation Date</th><th>SIM Status</th>{canDeleteDealerAllocation && <th>Actions</th>}</tr></thead>
                            <tbody>{allocatedStock.sims.map((item) => (
                                <tr key={item.allocation_id || item.id}>
                                    <td>{item.sim_no}</td>
                                    <td>{item.sim_type || '-'}</td>
                                    <td>{formatDate(item.allocation_date)}</td>
                                    <td>{getStatusLabel(item)}</td>
                                    {canDeleteDealerAllocation && <td><button type="button" className="icon-btn delete" title="Delete SIM allocation" aria-label={`Delete SIM ${item.sim_no} allocation`} onClick={() => setDeleteTarget({ ...item, asset_type: 'sim' })}><Trash2 size={16} /></button></td>}
                                </tr>
                            ))}</tbody>
                        </table>
                    </div>
                )}
            </form>
            )}
            </Modal>
            {deleteTarget && (
                <Modal
                    isOpen
                    onClose={() => !deleting && setDeleteTarget(null)}
                    title={`Delete dealer ${deleteTarget.asset_type} allocation`}
                    maxWidth="480px"
                    footer={
                        <>
                            <button type="button" className="btn btn-outline" onClick={() => setDeleteTarget(null)} disabled={deleting}>Cancel</button>
                            <button type="button" className="btn btn-danger" onClick={deleteDealerAllocation} disabled={deleting || !canDeleteDealerAllocation}>
                                {deleting ? 'Deleting...' : 'Confirm Delete'}
                            </button>
                        </>
                    }
                >
                    <p>Remove this {deleteTarget.asset_type} allocation from the selected dealer?</p>
                    <div className="details-grid">
                        <div><strong>{deleteTarget.asset_type === 'device' ? 'Device IMEI' : 'SIM number'}:</strong> {deleteTarget.asset_type === 'device' ? deleteTarget.imei_no : deleteTarget.sim_no}</div>
                        <div><strong>Dealer:</strong> {dealer?.dealer_name}</div>
                        <div><strong>Allocation date:</strong> {formatDate(deleteTarget.allocation_date)}</div>
                        <div><strong>Allocation status:</strong> {getStatusLabel(deleteTarget)}</div>
                    </div>
                    <p>The asset master and history are retained. Allocations with usage, lifecycle, payment, transfer, installation, or courier history cannot be removed.</p>
                </Modal>
            )}
        </>
    );
};

export default EditDealerModal;
