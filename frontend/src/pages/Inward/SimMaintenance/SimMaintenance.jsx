import { useState, useEffect } from 'react';
import { useAuth } from '../../../context/AuthContext';
import { Plus, Upload, Eye, Trash2, Edit, RotateCcw } from 'lucide-react';
import api from '../../../services/api';
import { formatDate } from '../../../utils/date';
import '../DeviceMaintenance/DeviceMaintenance.css';
import AddSimModal from './AddSimModal';
import EditSimModal from './EditSimModal';
import SimExcelUploadModal from './SimExcelUploadModal';
import Modal from '../../../components/Modal/Modal';
import Pagination from '../../../components/Pagination/Pagination';
import TableFilterBar, { emptyTableFilters } from '../../../components/TableFilterBar/TableFilterBar';
import RecordViewModal from '../../../components/RecordViewModal/RecordViewModal';

const SimMaintenance = () => {
    const { hasPermission, user } = useAuth();
    const isSuperAdmin = ['super admin', 'super_admin'].includes(
        String(user?.role?.name ?? user?.role ?? '').trim().toLowerCase()
    );
    const canEditSims = isSuperAdmin || hasPermission('sims.edit');
    const canDeleteSims = isSuperAdmin || hasPermission('sims.delete');
    const [sims, setSims] = useState([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState('');
    const [filters, setFilters] = useState(emptyTableFilters);
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [showArchivedSims, setShowArchivedSims] = useState(false);
    const [pagination, setPagination] = useState({ total: 0, page: 1, page_size: 10, total_pages: 1 });
    const [isAddModalOpen, setIsAddModalOpen] = useState(false);
    const [isExcelModalOpen, setIsExcelModalOpen] = useState(false);
    const [editingSim, setEditingSim] = useState(null);
    const [viewingSim, setViewingSim] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [unarchiveTarget, setUnarchiveTarget] = useState(null);
    

    const fetchSims = async (targetPage = page, targetPageSize = pageSize, targetFilters = filters) => {
        setLoading(true);
        try {
            const response = await api.get('/sims/list.php', {
                params: {
                    page: targetPage,
                    page_size: targetPageSize,
                    search: targetFilters.search || '',
                    simType: targetFilters.simType || '',
                    status: targetFilters.status || '',
                    date_from: targetFilters.date_from || '',
                    date_to: targetFilters.date_to || '',
                    include_archived: showArchivedSims ? '1' : '0'
                }
            });
            if (response.data.success) {
                setSims(response.data.data.sims || []);
                const nextPagination = response.data.data.pagination || { total: 0, page: targetPage, page_size: targetPageSize, total_pages: 1 };
                setPagination(nextPagination);
                if (targetPage > nextPagination.total_pages) setPage(Math.max(1, nextPagination.total_pages));
                setLoadError('');
            } else {
                setLoadError(response.data.message || 'Failed to fetch SIMs.');
            }
        } catch (error) {
            console.error('Failed to fetch sims', error);
            setLoadError(error.response?.data?.message || 'Failed to fetch SIMs.');
        } finally {
            setLoading(false);
        }
    };

    // const fetchValidities = async () => {
    //     try {
    //         const res = await api.get('/sim_validities/list.php').catch(() => ({ data: { success: true, data: { validities: [] } } }));
    //         const rawValidities = res.data?.data?.validities || [];
    //         const list = rawValidities
    //             .filter((v) => !v.status || String(v.status).toLowerCase() === 'active')
    //             .map((v) => `${v.months} Months`);
    //         setValidities(list);
    //     } catch (err) {
    //         console.error('Failed to load SIM validities', err);
    //     }
    // };

    const handleDeleteSim = async () => {
        if (!deleteTarget) return;

        try {
            const response = await api.post('/sims/delete.php', { id: deleteTarget.id });
            if (response.data.success) {
                setDeleteTarget(null);
                fetchSims();
            } else {
                window.alert(response.data.message || 'Failed to delete SIM');
            }
        } catch (error) {
            window.alert(error.response?.data?.message || 'Failed to delete SIM');
        }
    };

    const handleUnarchiveSim = async () => {
        if (!unarchiveTarget) return;
        try {
            const response = await api.post('/sims/unarchive.php', { id: unarchiveTarget.id });
            if (response.data.success) {
                setUnarchiveTarget(null);
                fetchSims();
            } else {
                window.alert(response.data.message || 'Failed to unarchive SIM');
            }
        } catch (error) {
            window.alert(error.response?.data?.message || 'Failed to unarchive SIM');
        }
    };

    useEffect(() => {
        fetchSims(page, pageSize, filters);
        // fetchValidities();
    }, [page, pageSize, filters, showArchivedSims]);

    const updateFilters = (nextFilters) => {
        setFilters(nextFilters);
        setPage(1);
    };

    const updatePageSize = (nextPageSize) => {
        setPageSize(nextPageSize);
    };

    const toggleArchivedSims = () => {
        setShowArchivedSims((current) => !current);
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
                    <h2>SIM Maintenance</h2>
                    <p className="page-subtitle">Receive, track, and manage SIM inventory.</p>
                </div>
                <div className="header-actions">
                    {canDeleteSims && (
                        <button className="btn btn-outline" type="button" onClick={toggleArchivedSims}>
                            {showArchivedSims ? 'Hide Archived' : 'Show Archived'}
                        </button>
                    )}
                    {hasPermission('sims.add') && (
                        <>
                            <button className="btn btn-outline" onClick={() => setIsExcelModalOpen(true)}>
                                <Upload size={16} /> Upload Excel
                            </button>
                            <button className="btn btn-primary" onClick={() => setIsAddModalOpen(true)}>
                                <Plus size={16} /> Add SIM
                            </button>
                        </>
                    )}
                </div>
            </div>

            <div className="card">
                <TableFilterBar
    filters={filters}
    onChange={updateFilters}
    onReset={() => updateFilters(emptyTableFilters())}
    items={sims}
    dateKeys={['purchase_date']}
    showSimType
    showStatus
    statusOptions={['Available', 'Allocated', 'Used']}
    searchPlaceholder="Search by SIM number, type, or notes..."
    gridCols={5}
/>

                <div className="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>Purchase Date</th>
                                <th>SIM No</th>
                                <th>SIM Type</th>
                                {/* <th>SIM Validity</th> */}
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr>
                                    <td colSpan="5" className="text-center">Loading SIMs...</td>
                                </tr>
                            ) : loadError ? (
                                <tr>
                                    <td colSpan="5" className="text-center">{loadError}</td>
                                </tr>
                            ) : sims.length === 0 ? (
                                <tr>
                                    <td colSpan="5" className="text-center empty-state">
                                        No records found for the selected filters.
                                    </td>
                                </tr>
                            ) : (
                                sims.map(sim => (
                                    <tr key={sim.id}>
                                        <td>{formatDate(sim.purchase_date)}</td>
                                        <td className="truncate-cell" title={sim.sim_no}>{sim.sim_no}</td>
                                        <td>{sim.sim_type || '-'}</td>
                                        <td>{sim.deleted_at ? <span className="badge badge-secondary">Archived</span> : getStatusBadge(sim.status)}</td>
                                        <td>
                                            <div className="action-buttons">
                                                <button className="icon-btn view" type="button" aria-label="View SIM" title="View" onClick={() => setViewingSim(sim)}><Eye size={16} /></button>
                                                {sim.deleted_at && canDeleteSims && (
                                                    <button className="icon-btn edit" type="button" aria-label="Unarchive SIM" title="Unarchive" onClick={() => setUnarchiveTarget(sim)}>
                                                        <RotateCcw size={16} />
                                                    </button>
                                                )}
                                                {canEditSims && !sim.deleted_at && <button className="icon-btn edit" type="button" aria-label="Edit SIM" onClick={() => setEditingSim(sim)}><Edit size={16} /></button>}
                                                {canDeleteSims && !sim.deleted_at && <button className="icon-btn delete" type="button" aria-label="Delete SIM" onClick={() => setDeleteTarget(sim)}><Trash2 size={16} /></button>}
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
                    itemName="SIMs"
                />
            </div>

            {isAddModalOpen && hasPermission('sims.add') && (
                <AddSimModal 
                    onClose={() => setIsAddModalOpen(false)} 
                    onSuccess={() => {
                        setIsAddModalOpen(false);
                        fetchSims();
                    }}
                />
            )}

            {isExcelModalOpen && hasPermission('sims.add') && (
                <SimExcelUploadModal 
                    onClose={() => setIsExcelModalOpen(false)} 
                    onSuccess={() => {
                        setIsExcelModalOpen(false);
                        fetchSims();
                    }}
                />
            )}

            {editingSim && canEditSims && (
                <EditSimModal
                    sim={editingSim}
                    onClose={() => setEditingSim(null)}
                    onSuccess={() => {
                        setEditingSim(null);
                        fetchSims();
                    }}
                />
            )}

            {viewingSim && <RecordViewModal isOpen onClose={() => setViewingSim(null)} title="SIM Details" record={viewingSim} fetchRecord={async (row) => (await api.get('/sims/list.php')).data.data.sims.find((sim) => String(sim.id) === String(row.id)) || row} fields={[{ label: 'SIM No', key: 'sim_no' }, { label: 'SIM Type', key: 'sim_type' }, { label: 'Purchase Date', key: 'purchase_date' }, { label: 'Status', key: 'status' }, { label: 'Owner', key: 'owner_name' }, { label: 'Allocation Date', key: 'allocation_date' }, { label: 'Software', key: 'software' }, { label: 'Payment Status', key: 'payment_status' }, { label: 'Notes', key: 'notes' }]} />}

            {deleteTarget && canDeleteSims && (
                <Modal
                    isOpen={Boolean(deleteTarget)}
                    onClose={() => setDeleteTarget(null)}
                    title="Delete SIM"
                    maxWidth="420px"
                    footer={
                        <>
                            <button type="button" className="btn btn-outline" onClick={() => setDeleteTarget(null)}>Cancel</button>
                            <button type="button" className="btn btn-danger" onClick={handleDeleteSim}>Delete</button>
                        </>
                    }
                >
                    <p>Are you sure you want to delete SIM <strong>{deleteTarget.sim_no}</strong>?</p>
                    {Number(deleteTarget.has_history_dependencies) === 1 && (
                        <p className="text-warning">
                            This SIM is referenced by allocations, activations, payment or renewal history, transfers, courier requests, or customer vehicles. It will be archived so history is preserved and it cannot be allocated again.
                        </p>
                    )}
                </Modal>
            )}

            {unarchiveTarget && canDeleteSims && (
                <Modal
                    isOpen={Boolean(unarchiveTarget)}
                    onClose={() => setUnarchiveTarget(null)}
                    title="Unarchive SIM"
                    maxWidth="420px"
                    footer={
                        <>
                            <button type="button" className="btn btn-outline" onClick={() => setUnarchiveTarget(null)}>Cancel</button>
                            <button type="button" className="btn btn-primary" onClick={handleUnarchiveSim}>Unarchive</button>
                        </>
                    }
                >
                    <p>Are you sure you want to unarchive SIM <strong>{unarchiveTarget.sim_no}</strong>?</p>
                </Modal>
            )}
        </div>
    );
};

export default SimMaintenance;
