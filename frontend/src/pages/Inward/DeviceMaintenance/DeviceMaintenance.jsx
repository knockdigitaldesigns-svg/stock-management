import { useState, useEffect } from 'react';
import { Download, Plus, Upload, Eye, Trash2, Edit } from 'lucide-react';
import api from '../../../services/api';
import { formatDate } from '../../../utils/date';
import './DeviceMaintenance.css';
import AddDeviceModal from './AddDeviceModal';
import EditDeviceModal from './EditDeviceModal';
import DeviceExcelUploadModal from './DeviceExcelUploadModal';
import Modal from '../../../components/Modal/Modal';
import Pagination from '../../../components/Pagination/Pagination';
import TableFilterBar, { emptyTableFilters } from '../../../components/TableFilterBar/TableFilterBar';
import useDeviceModels from '../../../hooks/useDeviceModels';
import RecordViewModal from '../../../components/RecordViewModal/RecordViewModal';
import { useAuth } from '../../../context/AuthContext';
import InventoryLookup from './InventoryLookup';

const DeviceMaintenance = () => {
    const { hasPermission, user } = useAuth();
    const isSuperAdmin = ['super admin', 'super_admin'].includes(
        String(user?.role?.name ?? user?.role ?? '').trim().toLowerCase()
    );
    const canEditDevices = isSuperAdmin || hasPermission('devices.edit');
    const canDeleteDevices = isSuperAdmin || hasPermission('devices.delete');
    const [devices, setDevices] = useState([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState('');
    const [filters, setFilters] = useState(emptyTableFilters);
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [showArchivedDevices, setShowArchivedDevices] = useState(false);
    const [pagination, setPagination] = useState({ total: 0, page: 1, page_size: 10, total_pages: 1 });
    const [isAddModalOpen, setIsAddModalOpen] = useState(false);
    const [isExcelModalOpen, setIsExcelModalOpen] = useState(false);
    const [editingDevice, setEditingDevice] = useState(null);
    const [viewingDevice, setViewingDevice] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const { models } = useDeviceModels();

    const fetchDevices = async (targetPage = page, targetPageSize = pageSize, targetFilters = filters) => {
        setLoading(true);
        try {
            const response = await api.get('/devices/list.php', {
                params: {
                    page: targetPage,
                    page_size: targetPageSize,
                    search: targetFilters.search || '',
                    device_model: targetFilters.deviceModel || '',
                    status: targetFilters.status || '',
                    date_from: targetFilters.date_from || '',
                    date_to: targetFilters.date_to || '',
                    include_archived: showArchivedDevices ? '1' : '0'
                }
            });
            if (response.data.success) {
                setDevices(response.data.data.devices || []);
                const nextPagination = response.data.data.pagination || { total: 0, page: targetPage, page_size: targetPageSize, total_pages: 1 };
                setPagination(nextPagination);
                if (targetPage > nextPagination.total_pages) setPage(Math.max(1, nextPagination.total_pages));
                setLoadError('');
            } else {
                setLoadError(response.data.message || 'Failed to fetch devices.');
            }
        } catch (error) {
            console.error('Failed to fetch devices', error);
            setLoadError(error.response?.data?.message || 'Failed to fetch devices.');
        } finally {
            setLoading(false);
        }
    };

    const handleDeleteDevice = async () => {
        if (!deleteTarget) return;

        try {
            const response = await api.post('/devices/delete.php', { id: deleteTarget.id });
            if (response.data.success) {
                setDeleteTarget(null);
                fetchDevices();
            } else {
                window.alert(response.data.message || 'Failed to delete device');
            }
        } catch (error) {
            window.alert(error.response?.data?.message || 'Failed to delete device');
        }
    };

    useEffect(() => {
        fetchDevices(page, pageSize, filters);
    }, [page, pageSize, filters, showArchivedDevices]);

    const updateFilters = (nextFilters) => {
        setFilters(nextFilters);
        setPage(1);
    };

    const updatePageSize = (nextPageSize) => {
        setPageSize(nextPageSize);
    };

    const toggleArchivedDevices = () => {
        setShowArchivedDevices((current) => !current);
        setPage(1);
    };

    const getStatusBadge = (status) => {
        switch(status) {
            case 'available': return <span className="badge badge-success">Available</span>;
            case 'allocated': return <span className="badge badge-warning">Allocated</span>;
            case 'used': return <span className="badge badge-info">Used</span>;
            default: return <span className="badge">{status}</span>;
        }
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Device Maintenance</h2>
                    <p className="page-subtitle">Receive, track, and manage device inventory.</p>
                </div>
                <div className="header-actions">
                    {canDeleteDevices && (
                        <button className="btn btn-outline" type="button" onClick={toggleArchivedDevices}>
                            {showArchivedDevices ? 'Hide Archived' : 'Show Archived'}
                        </button>
                    )}
                    {hasPermission('devices.add') && (
                        <>
                            <button className="btn btn-outline" onClick={() => setIsExcelModalOpen(true)}>
                                <Upload size={16} /> Upload Excel
                            </button>
                            <button className="btn btn-primary" onClick={() => setIsAddModalOpen(true)}>
                                <Plus size={16} /> Add Device
                            </button>
                        </>
                    )}
                </div>
            </div>

            <InventoryLookup />

            <div className="card">
                <TableFilterBar
                    filters={filters}
                    onChange={updateFilters}
                    onReset={() => updateFilters(emptyTableFilters())}
                    items={devices}
                    dateKeys={['purchase_date']}
                    showDeviceModel
                    deviceModelOptions={models.map((model) => model.label)}
                    showStatus
                    statusOptions={['Available', 'Allocated', 'Used']}
                    searchPlaceholder="Search by IMEI, model, or notes..."
                    gridCols={5}
                />

                <div className="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>Purchase Date</th>
                                <th>Device Model</th>
                                <th>Device Condition</th>
                                <th>IMEI No</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr>
                                    <td colSpan="6" className="text-center">Loading devices...</td>
                                </tr>
                            ) : loadError ? (
                                <tr>
                                    <td colSpan="6" className="text-center">{loadError}</td>
                                </tr>
                            ) : devices.length === 0 ? (
                                <tr>
                                    <td colSpan="6" className="text-center empty-state">
                                        No records found for the selected filters.
                                    </td>
                                </tr>
                            ) : (
                                devices.map(device => (
                                    <tr key={device.id}>
                                        <td>{formatDate(device.purchase_date)}</td>
                                        <td className="truncate-cell" title={device.model_name}>{device.model_name}</td>
                                        <td>{device.device_condition || 'New Device'}</td>
                                        <td className="truncate-cell" title={device.imei_no}>{device.imei_no}</td>
                                        <td>{device.deleted_at ? <span className="badge badge-secondary">Archived</span> : getStatusBadge(device.status)}</td>
                                        <td>
                                            <div className="action-buttons">
                                                <button className="icon-btn view" type="button" aria-label="View device" title="View" onClick={() => setViewingDevice(device)}><Eye size={16} /></button>
                                                {canEditDevices && !device.deleted_at && <button className="icon-btn edit" type="button" aria-label="Edit device" onClick={() => setEditingDevice(device)}><Edit size={16} /></button>}
                                                {canDeleteDevices && <button className="icon-btn delete" type="button" aria-label="Delete device" onClick={() => setDeleteTarget(device)}><Trash2 size={16} /></button>}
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
                    itemName="devices"
                />
            </div>

            {isAddModalOpen && hasPermission('devices.add') && (
                <AddDeviceModal 
                    onClose={() => setIsAddModalOpen(false)} 
                    onSuccess={() => {
                        setIsAddModalOpen(false);
                        fetchDevices();
                    }}
                />
            )}

            {isExcelModalOpen && hasPermission('devices.add') && (
                <DeviceExcelUploadModal 
                    onClose={() => setIsExcelModalOpen(false)} 
                    onSuccess={() => {
                        setIsExcelModalOpen(false);
                        fetchDevices();
                    }}
                />
            )}

            {editingDevice && canEditDevices && (
                <EditDeviceModal
                    device={editingDevice}
                    onClose={() => setEditingDevice(null)}
                    onSuccess={() => {
                        setEditingDevice(null);
                        fetchDevices();
                    }}
                />
            )}

            {viewingDevice && <RecordViewModal isOpen onClose={() => setViewingDevice(null)} title="Device Details" record={viewingDevice} fetchRecord={async (row) => (await api.get('/devices/list.php')).data.data.devices.find((device) => String(device.id) === String(row.id)) || row} fields={[{ label: 'Device Model', key: 'model_name' }, { label: 'Device Condition', key: 'device_condition' }, { label: 'IMEI No', key: 'imei_no' }, { label: 'Purchase Date', key: 'purchase_date' }, { label: 'Status', key: 'status' }, { label: 'Owner', key: 'owner_name' }, { label: 'Allocation Date', key: 'allocation_date' }, { label: 'Software', key: 'software' }, { label: 'Payment Status', key: 'payment_status' }, { label: 'Notes', key: 'notes' }]} />}

            {deleteTarget && canDeleteDevices && (
                <Modal
                    isOpen={Boolean(deleteTarget)}
                    onClose={() => setDeleteTarget(null)}
                    title="Delete device"
                    maxWidth="420px"
                    footer={
                        <>
                            <button type="button" className="btn btn-outline" onClick={() => setDeleteTarget(null)}>Cancel</button>
                            <button type="button" className="btn btn-danger" onClick={handleDeleteDevice}>Delete</button>
                        </>
                    }
                >
                    <p>Are you sure you want to permanently delete device <strong>{deleteTarget.imei_no}</strong>?</p>
                    <p className="text-warning">
                        This permanently removes the device and its linked allocations, stock/transfer and courier records, CRM installation-device progress, and matching customer vehicle, installation, payment, renewal, and verification records. The customer account and CRM lead remain. This action cannot be undone.
                    </p>
                </Modal>
            )}
        </div>
    );
};

export default DeviceMaintenance;
