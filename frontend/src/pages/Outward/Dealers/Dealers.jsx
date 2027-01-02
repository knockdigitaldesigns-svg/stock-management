import { useState, useEffect } from 'react';
import { Plus, Eye, Trash2, Edit, PackagePlus, Upload, Download } from 'lucide-react';
import api from '../../../services/api';
import { formatDate } from '../../../utils/date';
import { exportToExcel, exportToPDF } from '../../../utils/export';
import AddDealerModal from './AddDealerModal';
import EditDealerModal from './EditDealerModal';
import DealerExcelUploadModal from './DealerExcelUploadModal';
import AddStockAllocationModal from '../../../components/AddStockAllocationModal/AddStockAllocationModal';
import Modal from '../../../components/Modal/Modal';
import Pagination from '../../../components/Pagination/Pagination';
import PaymentModal from '../../../components/PaymentModal/PaymentModal';
import TableFilterBar, { emptyTableFilters } from '../../../components/TableFilterBar/TableFilterBar';
import RecordViewModal from '../../../components/RecordViewModal/RecordViewModal';
import CustomerCashCollections from '../../../components/CustomerCashCollections/CustomerCashCollections';
import { useAuth } from '../../../context/AuthContext';
import { showGlobalError } from '../../../context/ErrorContext';
import { fetchAllPaginatedRecords } from '../../../utils/fetchAllPaginatedRecords';

const Dealers = () => {
    const { hasPermission, refreshPermissions } = useAuth();
    const canManagePayments = hasPermission('dealers.edit') || hasPermission('stock.update');
    const canAddDealer = hasPermission('dealers.add');
    const canEditDealer = hasPermission('dealers.edit');
    const canDeleteDealer = hasPermission('dealers.delete');
    const canImportDealers = hasPermission('dealers.import');
    const canExportDealers = hasPermission('dealers.export');
    const canAllocateStock = hasPermission('stock.update');
    const canSettleCash = hasPermission('cash_collections.settle');
    const [dealers, setDealers] = useState([]);
    const [loading, setLoading] = useState(true);
    const [isExporting, setIsExporting] = useState(false);
    const [loadError, setLoadError] = useState('');
    const [filters, setFilters] = useState(emptyTableFilters);
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [pagination, setPagination] = useState({ total: 0, page: 1, page_size: 10, total_pages: 1 });
    const [isAddDealerModalOpen, setIsAddDealerModalOpen] = useState(false);
    const [isDealerUploadModalOpen, setIsDealerUploadModalOpen] = useState(false);
    const [isAddStockModalOpen, setIsAddStockModalOpen] = useState(false);
    const [editingDealer, setEditingDealer] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [paymentDealer, setPaymentDealer] = useState(null);
    const [viewingDealer, setViewingDealer] = useState(null);
    const [inventoryViewType, setInventoryViewType] = useState('all');
    const [cashDealer, setCashDealer] = useState(null);
    const [dealerDropdownResetKey, setDealerDropdownResetKey] = useState(0);
    const [masterData, setMasterData] = useState({
        platforms: [],
        deviceModels: [],
        simTypes: [],
        simValidities: [],
        installationStatuses: [],
        dealers: []
    });

    const getDealerListParams = (targetFilters = filters) => ({
        search: targetFilters.search || '',
        platform: targetFilters.platform || '',
        device_model: targetFilters.deviceModel || '',
        sim_type: targetFilters.simType || '',
        sim_validity: targetFilters.simValidity || '',
        installation_status: targetFilters.installationStatus || '',
        payment_status: targetFilters.paymentStatus || '',
        dealer_id: targetFilters.dealer_id || '',
        year: targetFilters.year || '',
        month: targetFilters.month || '',
        date_from: targetFilters.date_from || '',
        date_to: targetFilters.date_to || ''
    });

    const fetchDealers = async () => {
        setLoading(true);
        setLoadError('');
        try {
            const params = {
                ...getDealerListParams(),
                page,
                page_size: pageSize
            };
            const response = await api.get('/dealers/list.php', { params });
            if (response.data.success) {
                setDealers(response.data.data.dealers || []);
                const nextPagination = response.data.data.pagination || { total: 0, page, page_size: pageSize, total_pages: 1 };
                setPagination(nextPagination);
                if (page > nextPagination.total_pages) setPage(nextPagination.total_pages);
            } else {
                setDealers([]);
                setLoadError(response.data.message || 'Failed to load dealers.');
            }
        } catch (error) {
            console.error('Failed to fetch dealers', error);
            setDealers([]);
            setLoadError(error.response?.data?.message || 'Failed to load dealers.');
        } finally {
            setLoading(false);
        }
    };

    const exportDealers = async (format) => {
        setIsExporting(true);
        try {
            const records = await fetchAllPaginatedRecords('/dealers/list.php', 'dealers', {
                params: getDealerListParams()
            });
            const rows = records.map((dealer) => ({
                'Dealer ID': dealer.dealer_code,
                'Dealer Name': dealer.dealer_name,
                'Mobile No': dealer.mobile_no,
                'Device Count': dealer.available_device_count ?? dealer.device_count ?? 0,
                'SIM Count': dealer.available_sim_count ?? dealer.sim_count ?? 0
            }));
            if (format === 'excel') {
                exportToExcel(rows, 'Dealer_Management', 'Dealers');
            } else {
                const columns = [
                    { header: 'Dealer ID', key: 'Dealer ID' },
                    { header: 'Dealer Name', key: 'Dealer Name' },
                    { header: 'Mobile No', key: 'Mobile No' },
                    { header: 'Device Count', key: 'Device Count' },
                    { header: 'SIM Count', key: 'SIM Count' }
                ];
                exportToPDF(rows, 'Dealer_Management', 'DEALER MANAGEMENT', columns, { orientation: 'landscape' });
            }
        } catch (error) {
            console.error('Failed to export dealers', error);
            showGlobalError(error.response?.data?.message || error.message || 'Failed to export dealers.');
        } finally {
            setIsExporting(false);
        }
    };

    const fetchFilterMasters = async () => {
        try {
            const [rawPlatforms, rawDeviceTypes, rawValidities, rawSimTypes, dealersRes, installationStatusesRes] = await Promise.all([
                fetchAllPaginatedRecords('/platforms/list.php', 'platforms'),
                fetchAllPaginatedRecords('/device_types/list.php', 'device_types'),
                fetchAllPaginatedRecords('/sim_validities/list.php', 'validities'),
                fetchAllPaginatedRecords('/sim_types/list.php', 'sim_types'),
                api.get('/dealers/list.php?for_lookup=1'),
                api.get('/dealers/list.php?for_installation_statuses=1')
            ]);

            const activePlatforms = rawPlatforms
                .filter((p) => !p.status || String(p.status).toLowerCase() === 'active')
                .map((p) => p.platform_name);

            const deviceModels = rawDeviceTypes.map((dt) => dt.device_type);

            const simValidities = rawValidities
                .filter((v) => !v.status || String(v.status).toLowerCase() === 'active')
                .map((v) => `${v.months} Months`);

            const simTypes = [...new Set(rawSimTypes.map((st) => st.sim_type).filter(Boolean))];
            const dealers = (dealersRes.data?.data?.dealers || []).map((dealer) => ({
                value: String(dealer.id),
                label: dealer.dealer_name
            }));

            setMasterData({
                platforms: activePlatforms,
                deviceModels,
                simValidities,
                simTypes,
                installationStatuses: installationStatusesRes.data?.data?.installation_statuses || [],
                dealers
            });
        } catch (err) {
            console.error('Failed to load filter masters', err);
        }
    };

    const handleDeleteDealer = async () => {
        if (!deleteTarget) return;

        try {
            const response = await api.post('/dealers/delete.php', { id: deleteTarget.id });
            if (response.data.success) {
                setDeleteTarget(null);
                fetchDealers();
            } else {
                window.alert(response.data.message || 'Failed to delete dealer');
            }
        } catch (error) {
            window.alert(error.response?.data?.message || 'Failed to delete dealer');
        }
    };

    useEffect(() => {
        fetchDealers();
    }, [filters.search, filters.platform, filters.deviceModel, filters.simType, filters.simValidity, filters.installationStatus, filters.paymentStatus, filters.dealer_id, filters.year, filters.month, filters.date_from, filters.date_to, page, pageSize]);

    useEffect(() => {
        refreshPermissions().catch((error) => {
            showGlobalError(error.response?.data?.message || error.message || 'Unable to refresh permissions.');
        });
    }, [refreshPermissions]);

    useEffect(() => {
        fetchFilterMasters();
    }, []);

    const updateFilters = (nextFilters) => {
        setFilters(nextFilters);
        setPage(1);
    };

    const updatePageSize = (nextPageSize) => {
        setPageSize(nextPageSize);
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Dealer Management</h2>
                    <p className="page-subtitle">Manage dealer profiles, contact details, and allocated stock.</p>
                </div>
                <div className="header-actions">
                    {canExportDealers && <button className="btn btn-outline" disabled={isExporting || pagination.total === 0} onClick={() => exportDealers('excel')}>
                        <Download size={16} /> Export Excel
                    </button>}
                    {canExportDealers && <button className="btn btn-outline" disabled={isExporting || pagination.total === 0} onClick={() => exportDealers('pdf')}>
                        <Download size={16} /> Export PDF
                    </button>}
                    {canAllocateStock && <button className="btn btn-outline" onClick={() => setIsAddStockModalOpen(true)}>
                        <PackagePlus size={16} /> Add Device / SIM
                    </button>}
                        {canImportDealers && <button className="btn btn-outline" onClick={() => setIsDealerUploadModalOpen(true)}>
                            <Upload size={16} /> Upload Excel
                        </button>}
                    {canAddDealer && <button className="btn btn-primary" onClick={() => setIsAddDealerModalOpen(true)}>
                        <Plus size={16} /> Add Dealer
                    </button>}
                </div>
            </div>

            <div className="card">
                <TableFilterBar
                    filters={filters}
                    onChange={updateFilters}
                    onReset={() => {
                        updateFilters(emptyTableFilters());
                        setDealerDropdownResetKey((key) => key + 1);
                    }}
                    onSearch={fetchDealers}
                    items={dealers}
                    dateKeys={['enrolled_date']}
                    searchPlaceholder="Search dealer name, mobile, location, SIM number or IMEI number..."
                    platformOptions={masterData.platforms}
                    deviceModelOptions={masterData.deviceModels}
                    simTypeOptions={masterData.simTypes}
                    simValidityOptions={masterData.simValidities}
                    installationStatusOptions={masterData.installationStatuses}
                    dealerOptions={masterData.dealers}
                    dealerDropdownResetKey={dealerDropdownResetKey}
                    showDealer
                    showPlatform
                    showDeviceModel
                    showSimType
                    showSimValidity
                    showInstallationStatus
                    installationStatusNextRow={false}
                    showPaymentStatus
                    gridCols={5}
                    className="dealer-filter-card"
                />

                <div className="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>Dealer ID</th>
                                <th>Dealer Name</th>
                                <th>Mobile No</th>
                                <th>Location</th>
                                <th>Enrolled Date</th>
                                <th>Status</th>
                                <th>Installation Status</th>
                                <th>Software</th>
                                <th>Device Count</th>
                                <th>SIM Count</th>
                                <th>Payment Status</th>
                                <th>Total Price</th>
                                <th>Amount Paid</th>
                                <th>Pending Payment</th>
                                <th>Payment</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr>
                                    <td colSpan="16" className="text-center">Loading dealers...</td>
                                </tr>
                            ) : loadError ? (
                                <tr>
                                    <td colSpan="16" className="text-center empty-state">{loadError}</td>
                                </tr>
                            ) : dealers.length === 0 ? (
                                <tr>
                                    <td colSpan="16" className="text-center empty-state">
                                        No records found for the selected filters.
                                    </td>
                                </tr>
                            ) : (
                                dealers.map(dealer => (
                                    <tr key={dealer.id}>
                                        <td>{dealer.dealer_code}</td>
                                        <td className="truncate-cell" title={dealer.dealer_name}>{dealer.dealer_name}</td>
                                        <td>{dealer.mobile_no}</td>
                                        <td className="truncate-cell" title={dealer.location}>{dealer.location}</td>
                                        <td>{formatDate(dealer.enrolled_date)}</td>
                                        <td>
                                            <span className={`badge ${dealer.status === 'inactive' ? 'badge-danger' : 'badge-success'}`}>
                                                {dealer.status === 'inactive' ? 'Inactive' : 'Active'}
                                            </span>
                                        </td>
                                        <td>
                                            <span 
                                                className={`badge ${dealer.installation_status === 'Not Willing' ? 'badge-danger' : 'badge-info'}`}
                                                title={dealer.threshold_amount ? `Threshold: ₹${Number(dealer.threshold_amount).toFixed(2)}` : undefined}
                                            >
                                                {dealer.installation_status}
                                                {dealer.threshold_amount ? ` (₹${Number(dealer.threshold_amount).toFixed(0)})` : ''}
                                            </span>
                                        </td>
                                        <td>{dealer.software || '-'}</td>
                                        <td><button type="button" className="inventory-count-button" aria-label={`View devices assigned to ${dealer.dealer_name}`} onClick={() => { setInventoryViewType('devices'); setViewingDealer(dealer); }}>{dealer.available_device_count ?? dealer.device_count ?? 0}</button></td>
                                        <td><button type="button" className="inventory-count-button" aria-label={`View SIMs assigned to ${dealer.dealer_name}`} onClick={() => { setInventoryViewType('sims'); setViewingDealer(dealer); }}>{dealer.available_sim_count ?? dealer.sim_count ?? 0}</button></td>
                                        <td>{dealer.total_amount > 0 ? <span className={`badge ${dealer.payment_status === 'Paid' ? 'badge-success' : dealer.payment_status === 'Partially Paid' ? 'badge-warning' : 'badge-danger'}`}>{dealer.payment_status}</span> : '-'}</td>
                                        <td>₹{Number(dealer.total_amount || 0).toFixed(2)}</td>
                                        <td>₹{Number(dealer.amount_paid || 0).toFixed(2)}</td>
                                        <td>₹{Number(dealer.pending_amount || 0).toFixed(2)}</td>
                                        <td>{canManagePayments && <button type="button" className="btn btn-outline" onClick={() => setPaymentDealer(dealer)}>Payment</button>}</td>
                                        <td>
                                            <div className="action-buttons dealer-actions">
                                                {canSettleCash && <button className="btn btn-outline" type="button" onClick={() => setCashDealer(dealer)}>Cash</button>}
                                                <button className="icon-btn view" type="button" aria-label="View dealer" title="View" onClick={() => { setInventoryViewType('all'); setViewingDealer(dealer); }}><Eye size={16} /></button>
                                                {canEditDealer && <button className="icon-btn edit" type="button" aria-label="Edit dealer" onClick={() => setEditingDealer(dealer)}><Edit size={16} /></button>}
                                                {canDeleteDealer && <button className="icon-btn delete" type="button" aria-label="Delete dealer" onClick={() => setDeleteTarget(dealer)}><Trash2 size={16} /></button>}
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination
                    currentPage={page}
                    totalItems={pagination.total}
                    pageSize={pageSize}
                    onPageChange={setPage}
                    onPageSizeChange={updatePageSize}
                    itemName="dealers"
                />
            </div>

            {isAddDealerModalOpen && (
                <AddDealerModal 
                    onClose={() => setIsAddDealerModalOpen(false)} 
                    onSuccess={() => {
                        setIsAddDealerModalOpen(false);
                        fetchDealers();
                    }}
                />
            )}

            {isDealerUploadModalOpen && (
                <DealerExcelUploadModal
                    onClose={() => setIsDealerUploadModalOpen(false)}
                    onSuccess={() => {
                        setIsDealerUploadModalOpen(false);
                        fetchDealers();
                    }}
                />
            )}

            {isAddStockModalOpen && (
                <AddStockAllocationModal 
                    onClose={() => setIsAddStockModalOpen(false)}
                    onSuccess={() => {
                        setIsAddStockModalOpen(false);
                        fetchDealers();
                    }}
                    ownerType="dealer"
                    ownersList={dealers}
                />
            )}

            {editingDealer && (
                <EditDealerModal
                    dealer={editingDealer}
                    onClose={() => setEditingDealer(null)}
                    onSuccess={() => {
                        setEditingDealer(null);
                        fetchDealers();
                    }}
                    onStockUpdated={fetchDealers}
                />
            )}

            {deleteTarget && (
                <Modal
                    isOpen={Boolean(deleteTarget)}
                    onClose={() => setDeleteTarget(null)}
                    title="Delete dealer"
                    maxWidth="420px"
                    footer={
                        <>
                            <button type="button" className="btn btn-outline" onClick={() => setDeleteTarget(null)}>Cancel</button>
                            <button type="button" className="btn btn-danger" onClick={handleDeleteDealer}>Delete</button>
                        </>
                    }
                >
                    <p>Are you sure you want to delete this dealer?</p>
                </Modal>
            )}
            {paymentDealer && <PaymentModal dealer={paymentDealer} onClose={() => setPaymentDealer(null)} onSuccess={() => { setPaymentDealer(null); fetchDealers(); }} />}
            {viewingDealer && <RecordViewModal
                isOpen
                onClose={() => setViewingDealer(null)}
                title={inventoryViewType === 'all' ? 'Dealer Details' : `Assigned ${inventoryViewType === 'devices' ? 'Devices' : 'SIMs'} - ${viewingDealer.dealer_name}`}
                record={viewingDealer}
                fetchRecord={async (dealer) => { const details = (await api.get(`/stock/owner_details.php?owner_type=dealer&owner_id=${dealer.id}`)).data.data; return { ...dealer, ...details }; }}
                fields={[{ label: 'Dealer ID', key: 'dealer_code' }, { label: 'Dealer Name', key: 'dealer_name' }, { label: 'Mobile No', key: 'mobile_no' }, { label: 'Location', key: 'location' }, { label: 'Enrolled Date', key: 'enrolled_date' }, { label: 'Status', key: 'status', format: (value) => value === 'inactive' ? 'Inactive' : 'Active' }, { label: 'Installation Status', key: 'installation_status' }, { label: 'Threshold Amount', key: 'threshold_amount', format: (val) => val ? `₹${Number(val).toFixed(2)}` : '-' }, { label: 'Software', key: 'software' }, { label: 'Total Device', key: 'summary', format: (value) => value?.total_device ?? 0 }, { label: 'Used Device', key: 'summary', format: (value) => value?.used_device ?? 0 }, { label: 'Available Device', key: 'summary', format: (value) => value?.available_device ?? 0 }, { label: 'Total SIM', key: 'summary', format: (value) => value?.total_sim ?? 0 }, { label: 'Used SIM', key: 'summary', format: (value) => value?.used_sim ?? 0 }, { label: 'Available SIM', key: 'summary', format: (value) => value?.available_sim ?? 0 }, { label: 'Notes', key: 'notes' }]}
                renderDetails={(details) => <>
                    {inventoryViewType !== 'sims' && <>
                        <h4>Allocated Devices</h4>
                        <div className="table-container"><table><thead><tr><th>Device Model</th><th>IMEI No</th><th>Status</th></tr></thead><tbody>{(details.devices || []).length ? details.devices.map((device) => <tr key={device.allocation_id}><td>{device.model_name}</td><td>{device.imei_no}</td><td>{device.status}</td></tr>) : <tr><td colSpan="3" className="text-center">No devices assigned.</td></tr>}</tbody></table></div>
                    </>}
                    {inventoryViewType !== 'devices' && <>
                        <h4>Allocated SIMs</h4>
                        <div className="table-container"><table><thead><tr><th>SIM No</th><th>SIM Type</th><th>Given Date</th><th>Activation Date</th><th>Validity</th><th>Expiry / Renewal</th><th>Deactivation Date</th><th>SIM Status</th></tr></thead><tbody>{(details.sims || []).length ? details.sims.map((sim) => <tr key={sim.allocation_id}><td>{sim.sim_no}</td><td>{sim.sim_type || '-'}</td><td>{formatDate(sim.given_date)}</td><td>{formatDate(sim.activation_date)}</td><td>{sim.sim_validity_months ? `${sim.sim_validity_months} Months` : '-'}</td><td>{formatDate(sim.expiry_date)}</td><td>{formatDate(sim.deactivation_date)}</td><td>{sim.sim_status || '-'}</td></tr>) : <tr><td colSpan="8" className="text-center">No SIMs assigned.</td></tr>}</tbody></table></div>
                    </>}
                </>}
            />}
            {cashDealer && <Modal isOpen onClose={() => setCashDealer(null)} title={`Cash Collections - ${cashDealer.dealer_name}`} maxWidth="1250px" footer={<button type="button" className="btn btn-outline" onClick={() => setCashDealer(null)}>Close</button>}><CustomerCashCollections ownerId={cashDealer.id} recipientType="Dealer" onSaved={fetchDealers} /></Modal>}
        </div>
    );
};

export default Dealers;
