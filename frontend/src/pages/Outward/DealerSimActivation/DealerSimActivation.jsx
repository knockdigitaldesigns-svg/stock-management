import { useState, useEffect, useMemo, useRef } from 'react';
import api from '../../../services/api';
import { formatDate } from '../../../utils/date';
import { exportToExcel, exportToPDF } from '../../../utils/export';
import { showGlobalError } from '../../../context/ErrorContext';

import TableFilterBar from '../../../components/TableFilterBar/TableFilterBar';
import Pagination from '../../../components/Pagination/Pagination';
import Modal from '../../../components/Modal/Modal';
import SimStatusSummaryCards from '../../../components/SimStatusSummaryCards/SimStatusSummaryCards';
import { useAuth } from '../../../context/AuthContext';
import { Ban, Download, Edit2, Eye, Play, RotateCw, ShieldCheck, Signal, Trash2, Undo2, Upload } from 'lucide-react';
import DealerSimActivationEditModal from './DealerSimActivationEditModal';
import DealerSimActivationBulkUploadModal from './DealerSimActivationBulkUploadModal';
import DealerSimActivationBulkPaymentModal from './DealerSimActivationBulkPaymentModal';
import './DealerSimActivation.css';
import { fetchAllPaginatedRecords } from '../../../utils/fetchAllPaginatedRecords';

const simStatusBadgeClass = (status) => ({
    available: 'badge-info',
    active: 'badge-success',
    renewed: 'badge-success',
    expired: 'badge-warning',
    'safe custody': 'badge-warning',
    deactive: 'badge-danger'
}[String(status || '').trim().toLowerCase()] || 'badge-info');

const paymentStatusBadgeClass = (status) => ({
    paid: 'badge-success',
    'partially paid': 'badge-warning',
    'not paid': 'badge-danger'
}[String(status || '').trim().toLowerCase()] || 'badge-info');

const getPaymentOutstanding = (sim) => {
    const outstanding = Number(sim.total_pending_amount ?? sim.pending_amount ?? sim.allocation_pending_amount ?? 0);
    return Number.isFinite(outstanding) ? Math.max(0, outstanding) : 0;
};

const DealerSimActivation = () => {
    const { currentUser, hasPermission, refreshPermissions } = useAuth();
    const roleName = typeof currentUser?.role === 'string'
        ? currentUser.role
        : currentUser?.role?.name || currentUser?.role_name || '';
    const isDealerAccount = String(roleName).trim().toLowerCase() === 'dealer';
    const canBulkUpload = !isDealerAccount && hasPermission('dealer_sim_activation.import');
    const canViewActivation = hasPermission('dealer_sim_activation.view');
    const canEditActivation = !isDealerAccount && hasPermission('dealer_sim_activation.edit');
    const canEditActivatedSim = !isDealerAccount && hasPermission('dealer_sim_activation.edit_activated');
    const canUndoActivation = !isDealerAccount && hasPermission('dealer_sim_activation.undo');
    const canActivateActivation = hasPermission('dealer_sim_activation.activate');
    const canDeleteActivation = !isDealerAccount && hasPermission('dealer_sim_activation.delete');
    const showActions = !isDealerAccount;
    const tableColumnCount = 15 + Number(canEditActivation) + Number(canActivateActivation) + Number(showActions);
    const initialFilters = {
        search: '',
        dealer_id: '',
        simType: '',
        status: '',
        paymentStatus: '',
        sim_date: '',
        sim_date_operator: 'exact',
        simValidity: '',
        sim_date_from: '',
        sim_date_to: '',
        updated_date_from: '',
        updated_date_to: ''
    };

    const [sims, setSims] = useState([]);
    const [summaryCounts, setSummaryCounts] = useState(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);

    const [masters, setMasters] = useState({ dealers: [], simTypes: [], simValidities: [] });
    const [dateYears, setDateYears] = useState({ expiry_date: [], renewed_date: [], deactivation_date: [] });
    const [filters, setFilters] = useState(initialFilters);
    const [appliedFilters, setAppliedFilters] = useState(initialFilters);
    const [dealerDropdownResetKey, setDealerDropdownResetKey] = useState(0);

    const [activeSimModal, setActiveSimModal] = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [activatingAllocationId, setActivatingAllocationId] = useState(null);
    const [undoTarget, setUndoTarget] = useState(null);
    const [undoReason, setUndoReason] = useState('');
    const [undoing, setUndoing] = useState(false);
    const [isBulkUploadOpen, setIsBulkUploadOpen] = useState(false);
    const [uploadSuccess, setUploadSuccess] = useState('');
    const [selectedSims, setSelectedSims] = useState({});
    const [allFilteredSimsSelected, setAllFilteredSimsSelected] = useState(false);
    const [selectingAll, setSelectingAll] = useState(false);
    const [revalidatingSelection, setRevalidatingSelection] = useState(false);
    const [isBulkPaymentOpen, setIsBulkPaymentOpen] = useState(false);

    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [totalRecords, setTotalRecords] = useState(0);
    const latestFetchId = useRef(0);
    const selectionRequestId = useRef(0);
    const selectAllRef = useRef(null);
    const eligiblePageSims = sims.filter((sim) => getPaymentOutstanding(sim) > 0);
    const selectedSimIds = useMemo(
        () => Object.entries(selectedSims)
            .filter(([, sim]) => getPaymentOutstanding(sim) > 0)
            .map(([id]) => id),
        [selectedSims]
    );
    const pageSelectionCount = eligiblePageSims.filter((sim) => selectedSims[String(sim.allocation_id)]).length;
    const normalizedStatusFilter = String(filters.status || '').trim().toLowerCase();
    const selectedDateKey = normalizedStatusFilter === 'renewed'
        ? 'renewed_date'
        : normalizedStatusFilter === 'deactive'
            ? 'deactivation_date'
            : 'expiry_date';
    const selectedDateLabel = selectedDateKey === 'renewed_date'
        ? 'Renewed Date'
        : selectedDateKey === 'deactivation_date'
            ? 'Deactivation Date'
            : 'Expiry Date';

    useEffect(() => {
        if (selectAllRef.current) {
            selectAllRef.current.indeterminate = pageSelectionCount > 0 && !allFilteredSimsSelected;
        }
    }, [pageSelectionCount, allFilteredSimsSelected]);

    const buildFilterParams = (selectedFilters, exportAll = false) => {
        let validity_id = '';
        if (selectedFilters.simValidity) {
            const months = String(selectedFilters.simValidity).replace(/[^0-9]/g, '');
            const validity = masters.simValidities.find(v => String(v.months) === months);
            if (validity) validity_id = validity.id;
        }

        return new URLSearchParams({
            page: exportAll ? '1' : String(page),
            limit: exportAll ? '1' : String(pageSize),
            export_all: exportAll ? '1' : '0',
            search: selectedFilters.search || '',
            dealer_id: selectedFilters.dealer_id || '',
            sim_type: selectedFilters.simType || '',
            status: selectedFilters.status || '',
            payment_status: selectedFilters.paymentStatus || '',
            sim_date: selectedFilters.sim_date || '',
            sim_date_operator: selectedFilters.sim_date_operator || 'exact',
            sim_date_from: selectedFilters.sim_date_from || '',
            sim_date_to: selectedFilters.sim_date_to || '',
            updated_date_from: selectedFilters.updated_date_from || '',
            updated_date_to: selectedFilters.updated_date_to || '',
            validity_id
        });
    };

    const fetchMasters = async () => {
        try {
            const [dealers, simTypes, simValidities] = await Promise.all([
                isDealerAccount
                    ? Promise.resolve([])
                    : api.get('/dealers/list.php?for_lookup=1').then((response) => response.data.data?.dealers || []),
                fetchAllPaginatedRecords('/sim_types/list.php', 'sim_types'),
                fetchAllPaginatedRecords('/sim_validities/list.php', 'validities')
            ]);
            setMasters({
                dealers,
                simTypes,
                simValidities
            });
        } catch (err) {
            console.error('Failed to fetch filter masters', err);
        }
    };

    const fetchSims = async () => {
        const fetchId = ++latestFetchId.current;
        setLoading(true);
        setError(null);
        try {
            const params = buildFilterParams(appliedFilters);
            const response = await api.get(`/dealers/sim_activation_list.php?${params.toString()}`);
            if (fetchId !== latestFetchId.current) return;
            if (response.data.success) {
                setSims(response.data.data?.sims || []);
                setSummaryCounts(response.data.data?.summary_counts || null);
                setDateYears(response.data.data?.date_years || { expiry_date: [], renewed_date: [], deactivation_date: [] });
                const nextTotalRecords = Number(response.data.data?.pagination?.total_records || 0);
                setTotalRecords(nextTotalRecords);
                const totalPages = Math.max(1, Math.ceil(nextTotalRecords / pageSize));
                if (page > totalPages) setPage(totalPages);
            } else {
                setError(response.data.message || 'Failed to load SIMs');
            }
        } catch (err) {
            if (fetchId !== latestFetchId.current) return;
            setError(err.response?.data?.message || 'Error fetching SIMs');
        } finally {
            if (fetchId === latestFetchId.current) setLoading(false);
        }
    };

    const undoRenewal = async () => {
        if (!undoTarget || !undoReason.trim() || undoing) return;
        try {
            setUndoing(true);
            await api.post('/dealers/sim_activation_undo_renewal.php', {
                allocation_id: Number(undoTarget.allocation_id),
                history_id: Number(undoTarget.undo_history_id),
                reason: undoReason.trim()
            });
            setUndoTarget(null);
            setUndoReason('');
            setUploadSuccess('Dealer SIM renewal was undone successfully.');
            await fetchSims();
        } catch (err) {
            showGlobalError(err.response?.data?.message || err.message || 'Unable to undo the dealer SIM renewal.');
        } finally {
            setUndoing(false);
        }
    };

    const activateDealerSim = async (sim) => {
        const allocationId = Number(sim.allocation_id);
        const simValidityId = Number(sim.sim_validity_id);
        if (activatingAllocationId !== null) return;
        if (!allocationId) {
            setError('Unable to identify the SIM allocation to activate.');
            return;
        }
        if (!simValidityId) {
            setError('This SIM has no assigned validity and cannot be activated.');
            return;
        }

        const now = new Date();
        const activationDate = [
            now.getFullYear(),
            String(now.getMonth() + 1).padStart(2, '0'),
            String(now.getDate()).padStart(2, '0')
        ].join('-');

        setActivatingAllocationId(allocationId);
        setError(null);
        setUploadSuccess('');
        try {
            const response = await api.post('/dealers/sim_activation_update.php', {
                allocation_id: allocationId,
                action: 'update',
                activation_date: activationDate,
                sim_validity_id: simValidityId
            });
            if (!response.data.success) {
                throw new Error(response.data.message || 'Unable to activate this SIM.');
            }
            setUploadSuccess('Dealer SIM activated successfully.');
            await fetchSims();
        } catch (activationError) {
            setError(
                activationError.response?.data?.message
                || activationError.message
                || 'Unable to activate this SIM.'
            );
        } finally {
            setActivatingAllocationId(null);
        }
    };

    useEffect(() => {
        fetchMasters();
    }, []);

    useEffect(() => {
        refreshPermissions().catch((permissionError) => {
            showGlobalError(permissionError.response?.data?.message || permissionError.message || 'Unable to refresh permissions.');
        });
    }, [refreshPermissions]);

    useEffect(() => {
        fetchSims();
    }, [page, pageSize, appliedFilters, masters.simValidities]);

    const handleFilterChange = (newFilters) => {
        if (newFilters.status !== filters.status) {
            setFilters({
                ...newFilters,
                sim_date: '',
                sim_date_from: '',
                sim_date_to: ''
            });
            return;
        }
        setFilters(newFilters);
    };

    const handleSearch = () => {
        selectionRequestId.current += 1;
        setAllFilteredSimsSelected(false);
        setSelectingAll(false);
        setAppliedFilters({ ...filters });
        setPage(1);
    };

    const toggleSimSelection = (sim) => {
        const id = String(sim.allocation_id);
        selectionRequestId.current += 1;
        setSelectingAll(false);
        setAllFilteredSimsSelected(false);
        setSelectedSims((current) => {
            if (current[id]) {
                const next = { ...current };
                delete next[id];
                return next;
            }
            return { ...current, [id]: sim };
        });
    };

    const toggleSelectAllSims = async () => {
        const requestId = ++selectionRequestId.current;
        setSelectingAll(true);
        setError(null);
        try {
            const records = await getExportRows();
            if (requestId !== selectionRequestId.current) return;
            const eligibleRecords = records.filter((sim) => getPaymentOutstanding(sim) > 0);
            const filteredIds = new Set(eligibleRecords.map((sim) => String(sim.allocation_id)));
            if (allFilteredSimsSelected) {
                setSelectedSims((current) => Object.fromEntries(
                    Object.entries(current).filter(([id]) => !filteredIds.has(id))
                ));
                setAllFilteredSimsSelected(false);
            } else {
                setSelectedSims((current) => ({
                    ...current,
                    ...Object.fromEntries(
                        eligibleRecords.map((sim) => [String(sim.allocation_id), sim])
                    )
                }));
                setAllFilteredSimsSelected(eligibleRecords.length > 0);
            }
        } catch (selectionError) {
            if (requestId === selectionRequestId.current) {
                setError(selectionError.response?.data?.message || selectionError.message || 'Unable to select matching SIMs.');
            }
        } finally {
            if (requestId === selectionRequestId.current) setSelectingAll(false);
        }
    };

    const openBulkPayment = async () => {
        const selected = Object.values(selectedSims).filter((sim) => getPaymentOutstanding(sim) > 0);
        if (!selected.length || revalidatingSelection) return;

        setRevalidatingSelection(true);
        setError(null);
        try {
            const latestRecords = await Promise.all(selected.map(async (sim) => {
                const response = await api.get(`/dealers/sim_activation_get.php?allocation_id=${encodeURIComponent(sim.allocation_id)}`);
                if (!response.data.success || !response.data.data?.allocation) {
                    throw new Error(response.data.message || `Unable to revalidate SIM ${sim.sim_no}.`);
                }
                return response.data.data.allocation;
            }));
            const eligibleRecords = latestRecords.filter((sim) => getPaymentOutstanding(sim) > 0);
            setSelectedSims(Object.fromEntries(eligibleRecords.map((sim) => [String(sim.allocation_id), sim])));
            if (eligibleRecords.length !== selected.length) {
                setAllFilteredSimsSelected(false);
                setError('Some selected SIMs no longer have an outstanding balance and were removed from the selection.');
            }
            if (eligibleRecords.length > 0) setIsBulkPaymentOpen(true);
        } catch (selectionError) {
            setError(selectionError.response?.data?.message || selectionError.message || 'Unable to revalidate selected SIMs.');
        } finally {
            setRevalidatingSelection(false);
        }
    };

    const getExportRows = async () => {
        const params = buildFilterParams(appliedFilters, true);
        const response = await api.get(`/dealers/sim_activation_list.php?${params.toString()}`);
        if (!response.data.success) throw new Error(response.data.message || 'Failed to load SIM activations for export.');
        return response.data.data?.sims || [];
    };

    const exportColumns = [
        { header: 'S.No', key: 's_no' },
        { header: 'Dealer Name', key: 'dealer_name' },
        { header: 'SIM Number', key: 'sim_no' },
        { header: 'Given Date', key: 'given_date' },
        { header: 'Activation Date', key: 'activation_date' },
        { header: 'Next Renewal Date', key: 'renewal_date' },
        { header: 'SIM Type', key: 'sim_type' },
        { header: 'Validity', key: 'validity' },
        { header: 'Expiry Date', key: 'expiry_date' },
        { header: 'Deactivation Date', key: 'deactivation_date' },
        { header: 'Amount (₹)', key: 'total_payment_amount' },
        { header: 'Pending Amount (₹)', key: 'total_pending_amount' },
        { header: 'SIM Status', key: 'sim_status' },
        { header: 'Payment Status', key: 'payment_status' }
    ];

    const getFormattedExportRows = async () => {
        const records = await getExportRows();
        return records.map((sim, index) => ({
            s_no: index + 1,
            dealer_name: sim.dealer_name || '-',
            sim_no: sim.sim_no || '-',
            given_date: sim.given_date || '',
            activation_date: sim.activation_date || '',
            renewal_date: sim.renewal_date || '',
            sim_type: sim.sim_type || '-',
            validity: sim.validity_months ? `${sim.validity_months} Months` : '-',
            expiry_date: sim.expiry_date || '',
            deactivation_date: sim.deactivation_date || '',
            total_payment_amount: sim.total_payment_amount == null ? '-' : Number(sim.total_payment_amount).toFixed(2),
            total_pending_amount: sim.total_pending_amount == null ? '-' : Number(sim.total_pending_amount).toFixed(2),
            sim_status: sim.sim_status || 'Available',
            payment_status: sim.payment_status || '-'
        }));
    };

    const handleExportExcel = async () => {
        try {
            const exportRows = await getFormattedExportRows();
            if (!exportRows.length) {
                showGlobalError('No SIM activation records match the applied filters.');
                return;
            }
            exportToExcel(exportRows, 'Dealer_SIM_Activation', 'SIM Activations', { columns: exportColumns });
        } catch (exportError) {
            showGlobalError(exportError.response?.data?.message || exportError.message || 'Failed to export SIM activations.');
        }
    };

    const handleExportPdf = async () => {
        try {
            const exportRows = await getFormattedExportRows();
            if (!exportRows.length) {
                showGlobalError('No SIM activation records match the applied filters.');
                return;
            }
            exportToPDF(exportRows, 'Dealer_SIM_Activation', 'DEALER SIM ACTIVATION', exportColumns, {
                orientation: 'landscape',
                margin: { top: 30, right: 8, bottom: 12, left: 8 },
                styles: {
                    fontSize: 7,
                    cellPadding: 1.5,
                    overflow: 'linebreak',
                    valign: 'middle'
                },
                headStyles: {
                    fontSize: 7,
                    halign: 'center',
                    valign: 'middle'
                },
                columnStyles: {
                    0: { cellWidth: 9, halign: 'center' },
                    1: { cellWidth: 25 },
                    2: { cellWidth: 24 },
                    3: { cellWidth: 17, halign: 'center' },
                    4: { cellWidth: 18, halign: 'center' },
                    5: { cellWidth: 20, halign: 'center' },
                    6: { cellWidth: 14 },
                    7: { cellWidth: 13, halign: 'center' },
                    8: { cellWidth: 17, halign: 'center' },
                    9: { cellWidth: 19, halign: 'center' },
                    10: { cellWidth: 19, halign: 'right' },
                    11: { cellWidth: 19, halign: 'right' },
                    12: { cellWidth: 17 },
                    13: { cellWidth: 21 }
                }
            });
        } catch (exportError) {
            showGlobalError(exportError.response?.data?.message || exportError.message || 'Failed to export SIM activations.');
        }
    };

    const deleteSimActivation = async () => {
        if (!deleteTarget) return;
        setDeleting(true);
        setError(null);
        try {
            const response = await api.post('/dealers/sim_activation_delete.php', {
                allocation_id: deleteTarget.allocation_id
            });
            if (!response.data.success) throw new Error(response.data.message || 'Unable to delete SIM activation.');
            setDeleteTarget(null);
            setUploadSuccess('Dealer SIM activation deleted and SIM returned to available stock.');
            await fetchSims();
        } catch (deleteError) {
            setError(deleteError.response?.data?.message || deleteError.message || 'Unable to delete SIM activation.');
        } finally {
            setDeleting(false);
        }
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h1>Dealer SIM Activation</h1>
                    <p className="page-subtitle">Review and manage SIM activation records for dealers.</p>
                </div>
                {canBulkUpload && (
                    <button type="button" className="btn btn-primary" onClick={() => setIsBulkUploadOpen(true)}>
                        <Upload size={16} /> Upload Excel
                    </button>
                )}
            </div>

            {uploadSuccess && <div className="alert alert-success">{uploadSuccess}</div>}

            <SimStatusSummaryCards counts={summaryCounts} loading={loading} error={error || ''} />

            <div className="card">
                <div className="header-actions dealer-sim-bulk-actions" style={{ justifyContent: 'flex-end', marginBottom: 16 }}>
                    {canEditActivation && (
                        <>
                            <span className="dealer-sim-selected-count" role="status">Selected SIMs: {selectedSimIds.length}</span>
                            <button type="button" className="btn btn-primary" onClick={openBulkPayment} disabled={!selectedSimIds.length || selectingAll || revalidatingSelection}>
                                Close Payment
                            </button>
                        </>
                    )}
                    <button type="button" className="btn btn-outline" onClick={handleExportExcel} disabled={loading || totalRecords === 0}>
                        <Download size={16} /> Export Excel
                    </button>
                    <button type="button" className="btn btn-outline" onClick={handleExportPdf} disabled={loading || totalRecords === 0}>
                        <Download size={16} /> Export PDF
                    </button>
                </div>
                <TableFilterBar
                    filters={filters}
                    onChange={handleFilterChange}
                    onSearch={handleSearch}
                    dealerDropdownResetKey={dealerDropdownResetKey}
                    onReset={() => {
                        selectionRequestId.current += 1;
                        setSelectedSims({});
                        setAllFilteredSimsSelected(false);
                        setSelectingAll(false);
                        setFilters({ ...initialFilters });
                        setAppliedFilters({ ...initialFilters });
                        setDealerDropdownResetKey((key) => key + 1);
                        setPage(1);
                    }}
                    searchPlaceholder="Search SIM Number..."
                    showDealer={!isDealerAccount}
                    dealerOptions={!isDealerAccount ? masters.dealers.map(d => ({ value: d.id, label: d.dealer_name })) : undefined}
                    simTypeOptions={masters.simTypes.map(t => t.sim_type)}
                    statusOptions={['Available', 'Active', 'Renewed', 'Expired', 'Safe Custody', 'Deactive']}
                    statusPlaceholder="All Statuses"
                    showPaymentStatus
                    paymentStatusOptions={['Paid', 'Partially Paid', 'Not Paid']}
                    simValidityOptions={masters.simValidities.map(v => `${v.months} Months`)}
                    dateRangeFilters={[
                        { key: 'sim_date', label: selectedDateLabel },
                        { key: 'updated_date', label: 'Updated Date' }
                    ]}
                    customDateFilters={[
                        { key: 'sim_date', label: selectedDateLabel, years: dateYears[selectedDateKey] || [] }
                    ]}
                />

                {error && <div className="alert alert-danger">{error}</div>}

                <div className="table-container">
                    <table className="dealer-sim-activation-table">
                        <thead>
                            <tr>
                                {canEditActivation && (
                                    <th>
                                        <label className="dealer-sim-select-all">
                                            <input
                                                ref={selectAllRef}
                                                type="checkbox"
                                                checked={allFilteredSimsSelected}
                                                disabled={selectingAll || totalRecords === 0}
                                                onChange={toggleSelectAllSims}
                                                aria-label="Select All SIMs matching current filters"
                                            />
                                            <span>Select All SIMs</span>
                                        </label>
                                    </th>
                                )}
                                <th>S.No</th>
                                <th>Dealer Name</th>
                                <th>SIM Number</th>
                                <th>Given Date</th>
                                <th>Activation Date</th>
                                <th>Next Renewal Date</th>
                                <th>SIM Type</th>
                                <th>Validity</th>
                                <th>Expiry Date</th>
                                <th>Deactivation Date</th>
                                <th>Updated Date</th>
                                <th>Amount (₹)</th>
                                <th>Pending Amount (₹)</th>
                                <th>SIM Status</th>
                                <th>Payment Status</th>
                                {canActivateActivation && <th>Activate</th>}
                                {showActions && <th>Actions</th>}
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr>
                                    <td colSpan={tableColumnCount} className="text-center">Loading SIMs...</td>
                                </tr>
                            ) : sims.length === 0 ? (
                                <tr>
                                    <td colSpan={tableColumnCount} className="text-center empty-state">No SIMs found</td>
                                </tr>
                            ) : (
                                sims.map((sim, index) => (
                                    <tr key={sim.allocation_id}>
                                        {canEditActivation && (
                                            <td>
                                                <input
                                                    type="checkbox"
                                                    checked={Boolean(selectedSims[String(sim.allocation_id)])}
                                                    disabled={getPaymentOutstanding(sim) <= 0}
                                                    onChange={() => toggleSimSelection(sim)}
                                                    aria-label={`Select SIM ${sim.sim_no} for payment`}
                                                />
                                            </td>
                                        )}
                                        <td>{(page - 1) * pageSize + index + 1}</td>
                                        <td className="truncate-cell" title={sim.dealer_name}>{sim.dealer_name}</td>
                                        <td className="truncate-cell" title={sim.sim_no}>{sim.sim_no}</td>
                                        <td>{formatDate(sim.given_date)}</td>
                                        <td>{formatDate(sim.activation_date)}</td>
                                        <td>{formatDate(sim.renewal_date)}</td>
                                        <td>{sim.sim_type || '-'}</td>
                                        <td>{sim.validity_months ? `${sim.validity_months} Months` : '-'}</td>
                                        <td>{formatDate(sim.expiry_date)}</td>
                                        <td>{formatDate(sim.deactivation_date)}</td>
                                        <td>{formatDate(sim.updated_date)}</td>
                                        <td>{sim.total_payment_amount === null || sim.total_payment_amount === undefined ? '-' : `₹${Number(sim.total_payment_amount).toFixed(2)}`}</td>
                                        <td>{sim.total_pending_amount === null || sim.total_pending_amount === undefined ? '-' : `₹${Number(sim.total_pending_amount).toFixed(2)}`}</td>
                                        <td>
                                            <span className={`badge ${simStatusBadgeClass(sim.sim_status || 'Available')}`}>
                                                {sim.sim_status || 'Available'}
                                            </span>
                                        </td>
                                        <td>
                                            {sim.payment_status
                                                ? <span className={`badge ${paymentStatusBadgeClass(sim.payment_status)}`}>{sim.payment_status}</span>
                                                : '-'}
                                        </td>
                                        {canActivateActivation && (
                                            <td>
                                                {String(sim.sim_status || 'available').trim().toLowerCase() === 'available' ? (
                                                    <button
                                                        type="button"
                                                        className="icon-btn"
                                                        onClick={() => isDealerAccount
                                                            ? activateDealerSim(sim)
                                                            : setActiveSimModal({ allocationId: sim.allocation_id, mode: 'activate' })}
                                                        disabled={activatingAllocationId !== null}
                                                        aria-busy={activatingAllocationId === Number(sim.allocation_id)}
                                                        title={`Activate SIM ${sim.sim_no}`}
                                                        aria-label={`Activate SIM ${sim.sim_no}`}
                                                    >
                                                        <Signal size={16} />
                                                    </button>
                                                ) : '-'}
                                            </td>
                                        )}
                                        {showActions && <td>
                                            <div className="action-buttons">
                                                {canViewActivation && (
                                                    <button
                                                        type="button"
                                                        className="icon-btn view"
                                                        onClick={() => setActiveSimModal({ allocationId: sim.allocation_id, mode: 'view' })}
                                                        title="View SIM Activation"
                                                        aria-label={`View SIM Activation for ${sim.sim_no}`}
                                                    >
                                                        <Eye size={16} />
                                                    </button>
                                                )}
                                                {canViewActivation && String(sim.sim_status || 'available').trim().toLowerCase() !== 'available' && (
                                                    <button
                                                        type="button"
                                                        className="icon-btn edit"
                                                        onClick={() => setActiveSimModal({
                                                            allocationId: sim.allocation_id,
                                                            mode: 'edit'
                                                        })}
                                                        title="Edit SIM and Payment Details"
                                                        aria-label={`Edit SIM and Payment Details for ${sim.sim_no}`}
                                                    >
                                                        <Edit2 size={16} />
                                                    </button>
                                                )}
                                                {canEditActivation && (
                                                    <>
                                                        {['active', 'renewed', 'expired'].includes(String(sim.sim_status || '').toLowerCase()) && (
                                                            <>
                                                                <button type="button" className="icon-btn" onClick={() => setActiveSimModal({ allocationId: sim.allocation_id, mode: 'lifecycle', action: 'renew' })} title="Renew SIM" aria-label={`Renew SIM ${sim.sim_no}`}><RotateCw size={16} /></button>
                                                                <button type="button" className="icon-btn delete" onClick={() => setActiveSimModal({ allocationId: sim.allocation_id, mode: 'lifecycle', action: 'deactivate' })} title="Deactivate SIM" aria-label={`Deactivate SIM ${sim.sim_no}`}><Ban size={16} /></button>
                                                                <button type="button" className="icon-btn" onClick={() => setActiveSimModal({ allocationId: sim.allocation_id, mode: 'lifecycle', action: 'safe_custody' })} title="Move to Safe Custody" aria-label={`Move SIM ${sim.sim_no} to Safe Custody`}><ShieldCheck size={16} /></button>
                                                            </>
                                                        )}
                                                        {String(sim.sim_status || '').toLowerCase() === 'safe custody' && (
                                                            <>
                                                                <button type="button" className="icon-btn" onClick={() => setActiveSimModal({ allocationId: sim.allocation_id, mode: 'lifecycle', action: 'renew' })} title="Renew SIM" aria-label={`Renew SIM ${sim.sim_no}`}><RotateCw size={16} /></button>
                                                                <button type="button" className="icon-btn delete" onClick={() => setActiveSimModal({ allocationId: sim.allocation_id, mode: 'lifecycle', action: 'deactivate' })} title="Deactivate SIM" aria-label={`Deactivate SIM ${sim.sim_no}`}><Ban size={16} /></button>
                                                            </>
                                                        )}
                                                        {String(sim.sim_status || '').toLowerCase() === 'deactive' && (
                                                            <button type="button" className="icon-btn" onClick={() => setActiveSimModal({ allocationId: sim.allocation_id, mode: 'lifecycle', action: 'reactivate' })} title="Reactivate SIM" aria-label={`Reactivate SIM ${sim.sim_no}`}><Play size={16} /></button>
                                                        )}
                                                    </>
                                                )}
                                                {canUndoActivation && sim.undo_history_id && (
                                                    <button
                                                        type="button"
                                                        className="icon-btn"
                                                        onClick={() => {
                                                            setUndoReason('');
                                                            setUndoTarget(sim);
                                                        }}
                                                        title="Undo Renewal"
                                                        aria-label={`Undo latest renewal for SIM ${sim.sim_no}`}
                                                    >
                                                        <Undo2 size={16} />
                                                    </button>
                                                )}
                                                {canDeleteActivation && (
                                                    <button
                                                        type="button"
                                                        className="icon-btn delete"
                                                        onClick={() => setDeleteTarget(sim)}
                                                        title="Delete SIM Activation"
                                                        aria-label={`Delete SIM Activation for ${sim.sim_no}`}
                                                    >
                                                        <Trash2 size={16} />
                                                    </button>
                                                )}
                                            </div>
                                        </td>}
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination
                    currentPage={page}
                    pageSize={pageSize}
                    totalItems={totalRecords}
                    onPageChange={setPage}
                    onPageSizeChange={setPageSize}
                    itemName="SIMs"
                />
            </div>

            {activeSimModal && (
                <DealerSimActivationEditModal
                    allocationId={activeSimModal.allocationId}
                    mode={activeSimModal.mode}
                    lifecycleAction={activeSimModal.action}
                    canEditDetails={canEditActivatedSim}
                    canActivateAvailable={canActivateActivation}
                    canRecordPayment={canEditActivation && activeSimModal.mode !== 'activate'}
                    onClose={() => setActiveSimModal(null)}
                    onSuccess={async ({ action } = {}) => {
                        setActiveSimModal(null);
                        setUploadSuccess(action === 'lifecycle'
                            ? `${activeSimModal.action === 'safe_custody' ? 'Safe Custody' : activeSimModal.action.charAt(0).toUpperCase() + activeSimModal.action.slice(1)} action saved successfully.`
                            : action === 'activate'
                                ? 'Dealer SIM activated successfully.'
                                : 'Dealer SIM activation details updated successfully.');
                        await fetchSims();
                    }}
                    onPaymentSuccess={async () => {
                        setUploadSuccess('SIM payment recorded successfully.');
                        await fetchSims();
                    }}
                />
            )}
            {deleteTarget && (
                <Modal
                    isOpen
                    onClose={() => !deleting && setDeleteTarget(null)}
                    title="Delete Dealer SIM Activation"
                    maxWidth="440px"
                    footer={(
                        <>
                            <button type="button" className="btn btn-outline" onClick={() => setDeleteTarget(null)} disabled={deleting}>Cancel</button>
                            <button type="button" className="btn btn-danger" onClick={deleteSimActivation} disabled={deleting}>
                                {deleting ? 'Deleting...' : 'Delete SIM Activation'}
                            </button>
                        </>
                    )}
                >
                    <p>Delete the activation for SIM <strong>{deleteTarget.sim_no}</strong>? The SIM will be returned to available stock.</p>
                </Modal>
            )}
            {undoTarget && (
                <Modal
                    isOpen
                    onClose={() => !undoing && setUndoTarget(null)}
                    title="Undo Dealer SIM Renewal"
                    maxWidth="560px"
                    footer={(
                        <>
                            <button type="button" className="btn btn-outline" onClick={() => setUndoTarget(null)} disabled={undoing}>Cancel</button>
                            <button type="button" className="btn btn-danger" onClick={undoRenewal} disabled={undoing || !undoReason.trim()}>
                                {undoing ? 'Undoing...' : 'Confirm Undo Renewal'}
                            </button>
                        </>
                    )}
                >
                    <p>Undoing restores this SIM to the exact state recorded before the selected renewal. This does not remove the dealer, SIM, or payment history.</p>
                    <dl className="renewal-undo-details">
                        <dt>Dealer</dt><dd>{undoTarget.dealer_name || '-'}</dd>
                        <dt>Username</dt><dd>Not applicable</dd>
                        <dt>Mobile</dt><dd>{undoTarget.dealer_mobile_no || '-'}</dd>
                        <dt>Vehicle No</dt><dd>Not applicable</dd>
                        <dt>SIM No</dt><dd>{undoTarget.sim_no || '-'}</dd>
                        <dt>Current Renewal Date</dt><dd>{formatDate(undoTarget.renewal_date)}</dd>
                        <dt>Current Validity</dt><dd>{undoTarget.validity_months ? `${undoTarget.validity_months} Months` : '-'}</dd>
                    </dl>
                    <label className="form-group">
                        <span className="form-label">Undo Reason *</span>
                        <textarea className="form-control" maxLength={500} value={undoReason} onChange={(event) => setUndoReason(event.target.value)} required />
                    </label>
                </Modal>
            )}
            {isBulkUploadOpen && (
                <DealerSimActivationBulkUploadModal
                    onClose={() => setIsBulkUploadOpen(false)}
                    onSuccess={(count) => {
                        setIsBulkUploadOpen(false);
                        setUploadSuccess(`${count} SIMs activated successfully.`);
                        fetchSims();
                    }}
                />
            )}
            {isBulkPaymentOpen && (
                <DealerSimActivationBulkPaymentModal
                    selectedIds={selectedSimIds}
                    onClose={() => setIsBulkPaymentOpen(false)}
                    onSuccess={async () => {
                        setIsBulkPaymentOpen(false);
                        selectionRequestId.current += 1;
                        setSelectedSims({});
                        setAllFilteredSimsSelected(false);
                        setSelectingAll(false);
                        setUploadSuccess('Bulk SIM payment recorded successfully.');
                        await fetchSims();
                    }}
                />
            )}
        </div>
    );
};

export default DealerSimActivation;