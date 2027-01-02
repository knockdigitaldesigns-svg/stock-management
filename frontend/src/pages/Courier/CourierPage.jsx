import { useState, useCallback, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { Truck, Eye, Edit, Trash2, CheckCircle, XCircle, Plus, RefreshCw, AlertCircle, FileDown } from 'lucide-react';
import { jsPDF } from 'jspdf';
import autoTable from 'jspdf-autotable';
import api from '../../services/api';
import Pagination from '../../components/Pagination/Pagination';
import DateInput from '../../components/DateInput';
import { useAuth } from '../../context/AuthContext';
import { showGlobalError } from '../../context/ErrorContext';
import { formatDate } from '../../utils/date';
import CourierModal from './CourierModal';
import CourierUpdateModal from './CourierUpdateModal';
import RecordViewModal from '../../components/RecordViewModal/RecordViewModal';
import Modal from '../../components/Modal/Modal';
import './CourierPage.css';

const CourierPage = () => {
    const { hasPermission } = useAuth();
    const navigate = useNavigate();
    const [canApprove, setCanApprove] = useState(() => hasPermission('courier.approve'));
    const [approvalPermissionResolved, setApprovalPermissionResolved] = useState(false);
    const canAdd = hasPermission('courier.add');
    const canEdit = hasPermission('courier.edit');
    const canDelete = hasPermission('courier.delete');

    // --------------------------------------------------
    // STATE
    // --------------------------------------------------
    const [requests, setRequests]               = useState([]);
    const [loading, setLoading]                 = useState(true);
    const [activeTab, setActiveTab]             = useState('all'); // 'all' or 'pending'
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [pagination, setPagination] = useState({ total: 0, page: 1, page_size: 10, total_pages: 1 });
    const [pendingCount, setPendingCount] = useState(0);

    // Filters
    const [search, setSearch]                   = useState('');
    const [courierToFilter, setCourierToFilter] = useState('');
    const [assetTypeFilter, setAssetTypeFilter] = useState('');
    const [approvalStatusFilter, setApprovalStatusFilter] = useState('');
    const [courierStatusFilter, setCourierStatusFilter]   = useState('');
    const [dateFrom, setDateFrom]               = useState('');
    const [dateTo, setDateTo]                   = useState('');

    // Modal state
    const [showCreateModal, setShowCreateModal] = useState(false);
    const [editTarget, setEditTarget]           = useState(null);
    const [courierUpdateTarget, setCourierUpdateTarget] = useState(null);
    const [viewTarget, setViewTarget]           = useState(null);
    const [viewMasterData, setViewMasterData] = useState({
        platforms: [],
        vehicleTypes: [],
        deviceModels: [],
        validities: [],
        dealers: [],
        technicians: [],
        closureUsers: []
    });

    // Confirm Action Modals
    const [approveTarget, setApproveTarget]     = useState(null);
    const [rejectTarget, setRejectTarget]       = useState(null);
    const [deleteTarget, setDeleteTarget]       = useState(null);

    const [processing, setProcessing]           = useState(false);
    const [exporting, setExporting] = useState(false);
    const [exportNotice, setExportNotice] = useState('');

    // --------------------------------------------------
    // FETCH DATA
    // --------------------------------------------------
    const buildRequestParams = useCallback((targetPage, targetPageSize) => {
        const params = new URLSearchParams();
        if (search) params.append('search', search);
        if (courierToFilter) params.append('courier_to_person', courierToFilter);
        if (assetTypeFilter) params.append('asset_type', assetTypeFilter);

        if (activeTab === 'pending') {
            params.append('approval_status', 'Pending Approval');
        } else if (activeTab === 'activate_later') {
            params.append('activate_later', '1');
        } else if (approvalStatusFilter) {
            params.append('approval_status', approvalStatusFilter);
        }

        if (courierStatusFilter) params.append('courier_status', courierStatusFilter);
        if (dateFrom) params.append('date_from', dateFrom);
        if (dateTo) params.append('date_to', dateTo);
        params.append('page', targetPage);
        params.append('page_size', targetPageSize);
        return params;
    }, [search, courierToFilter, assetTypeFilter, activeTab, approvalStatusFilter, courierStatusFilter, dateFrom, dateTo]);

    const fetchRequests = useCallback(async () => {
        setLoading(true);
        try {
            const params = buildRequestParams(page, pageSize);
            const res = await api.get(`/courier/list.php?${params.toString()}`, { skipGlobalError: true });
            if (res.data?.success) {
                setRequests(res.data.data?.requests || []);
                setCanApprove(Boolean(res.data.data?.can_approve));
                const nextPagination = res.data.data?.pagination || { total: 0, page, page_size: pageSize, total_pages: 1 };
                setPagination(nextPagination);
                setPendingCount(Number(res.data.data?.pending_count || 0));
                if (page > nextPagination.total_pages) setPage(nextPagination.total_pages);
                setApprovalPermissionResolved(true);
            }
        } catch (err) {
            if (err.response?.status === 403) {
                setCanApprove(false);
                setApprovalPermissionResolved(true);
            }
            console.error('Failed to fetch courier requests', err);
            showGlobalError(err.response?.data?.message || 'Failed to fetch courier requests');
        } finally {
            setLoading(false);
        }
    }, [buildRequestParams, page, pageSize]);

    useEffect(() => {
        if (approvalPermissionResolved && !canApprove && activeTab === 'pending') {
            setActiveTab('all');
            updateFilter(setApprovalStatusFilter, '');
        }
    }, [canApprove, approvalPermissionResolved, activeTab]);

    useEffect(() => {
        fetchRequests();
    }, [fetchRequests]);

    useEffect(() => {
        if (!viewTarget?.id) return undefined;
        let active = true;
        const fetchViewDetails = async () => {
            try {
                const [requestResponse, masterResponse, closureResponse] = await Promise.all([
                    api.get('/courier/list.php', {
                        params: { request_id: viewTarget.id, page: 1, page_size: 1 },
                        skipGlobalError: true
                    }),
                    api.get('/courier/available_stock.php', { skipGlobalError: true }),
                    api.get('/users/list.php?scope=lead_closure_by_users', { skipGlobalError: true })
                ]);
                if (!active) return;
                const exactRequest = (requestResponse.data?.data?.requests || [])
                    .find((request) => Number(request.id) === Number(viewTarget.id));
                if (exactRequest) setViewTarget(exactRequest);
                const master = masterResponse.data?.data || {};
                setViewMasterData({
                    platforms: master.platforms || [],
                    vehicleTypes: master.vehicle_types || [],
                    deviceModels: master.device_models || [],
                    validities: master.validities || [],
                    dealers: master.dealers || [],
                    technicians: master.technicians || []
                });
                setViewMasterData((current) => ({
                    ...current,
                    closureUsers: closureResponse.data?.data?.users || []
                }));
            } catch (error) {
                console.error('Failed to fetch complete courier request details.', error);
            }
        };
        fetchViewDetails();
        return () => { active = false; };
    }, [viewTarget?.id]);

    // --------------------------------------------------
    // HANDLERS FOR APPROVE, REJECT, DELETE
    // --------------------------------------------------
    const handleConfirmApprove = async () => {
        if (!approveTarget) return;
        setProcessing(true);
        try {
            const res = await api.post('/courier/approve.php', { id: approveTarget.id });
            if (res.data?.success) {
                setApproveTarget(null);
                fetchRequests();
            } else {
                showGlobalError(res.data?.message || 'Failed to approve courier request');
            }
        } catch (err) {
            showGlobalError(err.response?.data?.message || 'Error approving courier request');
        } finally {
            setProcessing(false);
        }
    };

    const handleConfirmReject = async () => {
        if (!rejectTarget) return;
        setProcessing(true);
        try {
            const res = await api.post('/courier/reject.php', { id: rejectTarget.id });
            if (res.data?.success) {
                setRejectTarget(null);
                fetchRequests();
            } else {
                showGlobalError(res.data?.message || 'Failed to reject courier request');
            }
        } catch (err) {
            showGlobalError(err.response?.data?.message || 'Error rejecting courier request');
        } finally {
            setProcessing(false);
        }
    };

    const handleConfirmDelete = async () => {
        if (!deleteTarget) return;
        setProcessing(true);
        try {
            const res = await api.post('/courier/delete.php', { id: deleteTarget.id });
            if (res.data?.success) {
                setDeleteTarget(null);
                fetchRequests();
            } else {
                showGlobalError(res.data?.message || 'Failed to delete courier request');
            }
        } catch (err) {
            showGlobalError(err.response?.data?.message || 'Error deleting courier request');
        } finally {
            setProcessing(false);
        }
    };

    // --------------------------------------------------
    // PAGINATION
    // --------------------------------------------------
    const updateFilter = (setter, value) => {
        setter(value);
        setPage(1);
    };

    const updatePageSize = (nextPageSize) => {
        setPageSize(nextPageSize);
        setPage(1);
    };

    const resetFilters = () => {
        updateFilter(setSearch, '');
        updateFilter(setCourierToFilter, '');
        updateFilter(setAssetTypeFilter, '');
        updateFilter(setApprovalStatusFilter, '');
        updateFilter(setCourierStatusFilter, '');
        updateFilter(setDateFrom, '');
        updateFilter(setDateTo, '');
    };

    const exportCourierPdf = async () => {
        if (dateFrom && dateTo && dateFrom > dateTo) {
            setExportNotice('Courier From Date must be on or before Courier To Date.');
            return;
        }
        setExporting(true);
        setExportNotice('');
        try {
            const records = [];
            let targetPage = 1;
            let totalPages = 1;
            do {
                const params = buildRequestParams(targetPage, 100);
                const response = await api.get(`/courier/list.php?${params.toString()}`, { skipGlobalError: true });
                if (!response.data?.success) {
                    throw new Error(response.data?.message || 'Unable to load courier report records.');
                }
                const data = response.data.data || {};
                records.push(...(Array.isArray(data.requests) ? data.requests : []));
                totalPages = Math.max(1, Number(data.pagination?.total_pages) || 1);
                targetPage += 1;
            } while (targetPage <= totalPages);

            if (records.length === 0) {
                setExportNotice('No courier records match the selected filters.');
                return;
            }

            const headers = [
                'S.No',
                'Request ID',
                'Courier Date',
                'Recipient Type',
                'Recipient Name',
                'Asset Type',
                'Device Model',
                'Device IMEI',
                'SIM Type',
                'SIM Number',
                'Courier Status',
                'Approval / Verification',
                'Courier Via',
                'Tracking ID'
            ];
            const body = records.map((record, index) => [
                index + 1,
                record.request_code || '',
                record.courier_date ? formatDate(record.courier_date) : '-',
                record.courier_to_person || '-',
                record.recipient_name || record.dealer_name || record.technician_name || record.customer_name || '-',
                getAssetTypeDisplay(record),
                record.device_model || '-',
                record.imei_no || '-',
                record.sim_type || '-',
                record.sim_no || '-',
                record.courier_status || 'Pending',
                record.recipient_verification_status || record.approval_status || '-',
                record.courier_send_via || '-',
                record.tracking_id || '-'
            ]);
            const now = new Date();
            const fileDate = [
                now.getFullYear(),
                String(now.getMonth() + 1).padStart(2, '0'),
                String(now.getDate()).padStart(2, '0')
            ].join('');
            const doc = new jsPDF({ orientation: 'landscape', format: 'a3' });
            doc.setFontSize(14);
            doc.text('Courier Report', 14, 11);
            doc.setFontSize(7);
            const filterSummary = [
                `Courier Date: ${dateFrom ? formatDate(dateFrom) : 'Any'} to ${dateTo ? formatDate(dateTo) : 'Any'}`,
                `Recipient: ${courierToFilter || 'All'}`,
                `Search: ${search || 'All'}`,
                `Asset: ${assetTypeFilter || 'All'}`,
                `Courier Status: ${courierStatusFilter || 'All'}`,
                `Approval Status: ${activeTab === 'pending' ? 'Pending Approval' : approvalStatusFilter || 'All'}`
            ].join(' | ');
            const filterLines = doc.splitTextToSize(filterSummary, doc.internal.pageSize.getWidth() - 28);
            doc.text(filterLines, 14, 16);
            doc.text(`Generated: ${now.toLocaleString()} | Records: ${records.length}`, 14, 17 + filterLines.length * 3);
            autoTable(doc, {
                head: [headers],
                body,
                startY: 22 + filterLines.length * 3,
                showHead: 'everyPage',
                styles: { fontSize: 6, cellPadding: 1.5, overflow: 'linebreak' },
                headStyles: { fillColor: [37, 99, 235] },
                margin: { left: 10, right: 10 },
                didDrawPage: () => {
                    doc.setFontSize(8);
                    doc.text(`Page ${doc.getNumberOfPages()}`, doc.internal.pageSize.getWidth() - 20, doc.internal.pageSize.getHeight() - 7);
                }
            });
            doc.save(`Courier_Report_${fileDate}.pdf`);
            setExportNotice(`Exported ${records.length} courier records to PDF.`);
        } catch (error) {
            showGlobalError(error.response?.data?.message || error.message || 'Failed to export courier report.');
        } finally {
            setExporting(false);
        }
    };

    // Helper to determine and format asset type display (DEVICE, SIM, BOTH)
    const getAssetTypeDisplay = (row) => {
        if (!row) return '-';
        const raw = String(row.asset_type || '').trim().toLowerCase();
        if (raw === 'both' || raw.includes('both')) return 'BOTH';
        if (raw === 'device') return 'DEVICE';
        if (raw === 'sim') return 'SIM';

        const deviceCount = Number(row.device_count || 0);
        const simCount = Number(row.sim_count || 0);
        const hasDevice = Boolean(deviceCount > 0 || row.device_id || row.imei_no || row.device_model || row.device_model_id);
        const hasSim = Boolean(simCount > 0 || row.sim_id || row.sim_no || row.sim_type);

        if (hasDevice && hasSim) return 'BOTH';
        if (hasDevice) return 'DEVICE';
        if (hasSim) return 'SIM';

        return '-';
    };

    return (
        <div className="page-container">
            
            {/* Header */}
            <div className="page-header">
                <div>
                    <h2>Courier</h2>
                    <p className="page-subtitle">Review courier requests and manage approvals and dispatch.</p>
                </div>
                <div className="header-actions">
                    <button
                        className="btn btn-outline"
                        onClick={exportCourierPdf}
                        disabled={exporting}
                        title="Download a PDF report using the selected filters"
                    >
                        <FileDown size={16} /> {exporting ? 'Preparing PDF...' : 'Download PDF'}
                    </button>
                    <button
                        className="btn btn-outline"
                        onClick={fetchRequests}
                        title="Refresh"
                    >
                        <RefreshCw size={16} /> Refresh
                    </button>

                    {canAdd && (
                        <button
                            className="btn btn-primary"
                            onClick={() => setShowCreateModal(true)}
                        >
                            <Plus size={16} /> Create Courier Request
                        </button>
                    )}
                </div>
            </div>
            {exportNotice && <div className="alert alert-info" role="status">{exportNotice}</div>}

            {/* Navigation Tabs */}
            <div className="tabs-container">
                <button
                    className={`tab-btn ${activeTab === 'all' ? 'active' : ''}`}
                    onClick={() => { setActiveTab('all'); updateFilter(setApprovalStatusFilter, ''); }}
                >
                    All Courier Requests
                </button>
                {canApprove && (
                    <button
                        className={`tab-btn ${activeTab === 'pending' ? 'active' : ''}`}
                        onClick={() => { setActiveTab('pending'); updateFilter(setApprovalStatusFilter, 'Pending Approval'); }}
                    >
                        Pending Admin Approvals
                        {pendingCount > 0 && activeTab !== 'pending' && (
                            <span className="badge badge-warning" style={{ marginLeft: '6px' }}>{pendingCount}</span>
                        )}
                    </button>
                )}
                {(canApprove || canEdit) && (
                    <button
                        className={`tab-btn ${activeTab === 'activate_later' ? 'active' : ''}`}
                        onClick={() => {
                            setActiveTab('activate_later');
                            updateFilter(setApprovalStatusFilter, '');
                            updateFilter(setCourierStatusFilter, '');
                        }}
                    >
                        Activate Later
                    </button>
                )}
            </div>

            {/* Filter Bar */}
            <div className="card courier-filter-card">
                <div className="courier-filter-section">
                    
                    {/* ROW 1: [ Recipient Search ] [ Recipient Type ] [ Asset Type ] */}
                    <div className="courier-filter-row">
                        {/* Search */}
                        <div className="courier-filter-col">
                            <label className="courier-filter-label">Recipient / Asset Search</label>
                            <input
                                type="text"
                                className="courier-filter-control"
                                placeholder="Search dealer, technician, customer, IMEI, SIM, tracking ID..."
                                value={search}
                                onChange={(e) => updateFilter(setSearch, e.target.value)}
                            />
                        </div>

                        {/* Courier To Filter */}
                        <div className="courier-filter-col">
                            <label className="courier-filter-label">Recipient Type</label>
                            <select
                                className="courier-filter-control"
                                value={courierToFilter}
                                onChange={(e) => updateFilter(setCourierToFilter, e.target.value)}
                            >
                                <option value="">All Recipients</option>
                                <option value="Dealer">Dealer</option>
                                <option value="Technician">Technician</option>
                                <option value="Customer">Customer</option>
                            </select>
                        </div>

                        {/* Asset Type Filter */}
                        <div className="courier-filter-col">
                            <label className="courier-filter-label">Asset Type</label>
                            <select
                                className="courier-filter-control"
                                value={assetTypeFilter}
                                onChange={(e) => updateFilter(setAssetTypeFilter, e.target.value)}
                            >
                                <option value="">All Asset Types</option>
                                <option value="device">Device Only</option>
                                <option value="sim">SIM Only</option>
                                <option value="both">Both</option>
                            </select>
                        </div>
                    </div>

                    {/* ROW 2: [ Courier Status ] [ Courier From Date ] [ Courier To Date ] */}
                    <div className="courier-filter-row">
                        {/* Courier Status Filter */}
                        <div className="courier-filter-col">
                            <label className="courier-filter-label">Courier Status</label>
                            <select
                                className="courier-filter-control"
                                value={courierStatusFilter}
                                onChange={(e) => updateFilter(setCourierStatusFilter, e.target.value)}
                            >
                                <option value="">All Courier Statuses</option>
                                <option value="Pending">Pending</option>
                                <option value="Reached">Reached</option>
                                <option value="Not Reached">Not Reached</option>
                            </select>
                        </div>

                        {/* Date From */}
                        <div className="courier-filter-col">
                            <label className="courier-filter-label">Courier From Date</label>
                            <DateInput
                                className="courier-filter-control"
                                value={dateFrom}
                                onChange={(value) => updateFilter(setDateFrom, value)}
                            />
                        </div>

                        {/* Date To */}
                        <div className="courier-filter-col">
                            <label className="courier-filter-label">Courier To Date</label>
                            <DateInput
                                className="courier-filter-control"
                                value={dateTo}
                                onChange={(value) => updateFilter(setDateTo, value)}
                            />
                        </div>
                    </div>

                    {/* ROW 3: [ Approval Status ] [ Reset Filters ] */}
                    <div className="courier-filter-row">
                        <div className="courier-filter-col">
                            {activeTab === 'all' ? (
                                <>
                                    <label className="courier-filter-label">Approval Status</label>
                                    <select
                                        className="courier-filter-control"
                                        value={approvalStatusFilter}
                                        onChange={(e) => updateFilter(setApprovalStatusFilter, e.target.value)}
                                    >
                                        <option value="">All Approval Statuses</option>
                                        {canApprove && <option value="Pending Approval">Pending Approval</option>}
                                        <option value="Approved">Approved</option>
                                        <option value="Rejected">Rejected</option>
                                    </select>
                                </>
                            ) : (
                                <div className="courier-filter-col-placeholder" aria-hidden="true" />
                            )}
                        </div>
                        <div className="courier-filter-col-placeholder" aria-hidden="true" />
                        <div className="courier-filter-row-reset" style={{ display: 'flex', justifyContent: 'flex-end' }}>
                            <button
                                type="button"
                                className="courier-filter-reset-btn"
                                onMouseDown={(event) => event.preventDefault()}
                                onClick={resetFilters}
                            >
                                Reset Filters
                            </button>
                        </div>
                    </div>

                </div>
            </div>

            {/* Main Table Container */}
            <div className="card courier-table-card">
                <div className="table-container courier-table-container">
                    <table className="courier-table">
                        <thead>
                            <tr>
                                <th className="col-req-id">Request ID</th>
                                <th className="col-courier-to">Courier To</th>
                                <th className="col-name">Name</th>
                                <th className="col-status">Status</th>
                                <th className="col-asset-type">Asset Type</th>
                                <th className="col-device-model">Device Model</th>
                                <th className="col-imei">IMEI No</th>
                                <th className="col-sim-type">SIM Type</th>
                                <th className="col-sim-no">SIM No</th>
                                <th className="col-software">Software</th>
                                <th className="col-send-via">Courier Send Via</th>
                                <th className="col-courier-date">Courier Date</th>
                                <th className="col-tracking-id">Tracking ID</th>
                                <th className="col-courier-status">Courier Status</th>
                                <th className="col-approval-status">Approval Status</th>
                                <th className="col-requested-by">Requested By</th>
                                <th className="col-datetime">Date &amp; Time</th>
                                <th className="col-actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr>
                                    <td colSpan="18" className="text-center" style={{ padding: '2rem' }}>
                                        Loading courier requests...
                                    </td>
                                </tr>
                            ) : requests.length === 0 ? (
                                <tr>
                                    <td colSpan="18" className="text-center empty-state" style={{ padding: '2rem' }}>
                                        No courier requests found.
                                    </td>
                                </tr>
                            ) : (
                                requests.map((row) => {
                                    const canAssignCustomerDevice = canApprove
                                        && row.approval_status === 'Pending Approval'
                                        && row.courier_to_person === 'Customer'
                                        && ['device', 'both'].includes(row.asset_type)
                                        && Number(row.device_model_id) > 0
                                        && !Number(row.device_id);
                                    return (
                                    <tr key={row.id}>
                                        <td className="col-req-id"><strong>{row.request_code}</strong></td>
                                        <td className="col-courier-to">
                                            <span className={`badge ${
                                                row.courier_to_person === 'Technician' ? 'badge-primary' : 
                                                row.courier_to_person === 'Customer' ? 'badge-warning' : 
                                                'badge-info'
                                            }`}>
                                                {row.courier_to_person || 'Dealer'}
                                                {row.is_new_customer ? ' (New)' : ''}
                                            </span>
                                        </td>
                                        <td className="col-name">
                                            <div className="courier-cell-wrap" title={row.recipient_name || row.dealer_name || row.technician_name || ''} style={{ fontWeight: 500 }}>
                                                {row.recipient_name || row.dealer_name || row.technician_name || '-'}
                                            </div>
                                        </td>
                                        <td className="col-status">
                                            <span className={`badge ${row.is_new_customer ? 'badge-warning' : 'badge-info'}`}>
                                                {row.recipient_status || row.dealer_status || '-'}
                                            </span>
                                        </td>
                                        <td className="col-asset-type">{getAssetTypeDisplay(row)}</td>
                                        <td className="col-device-model">
                                            <div className="courier-cell-wrap" title={row.device_model || ''}>
                                                {row.device_model || '-'}
                                            </div>
                                        </td>
                                        <td className="col-imei">
                                            <div className="courier-cell-code" title={row.imei_no || ''}>
                                                {row.imei_no || '-'}
                                            </div>
                                        </td>
                                        <td className="col-sim-type">{row.sim_type || '-'}</td>
                                        <td className="col-sim-no">
                                            <div className="courier-cell-code" title={row.sim_no || ''}>
                                                {row.sim_no || '-'}
                                            </div>
                                        </td>
                                        <td className="col-software">
                                            <div className="courier-cell-wrap" title={row.software || ''}>
                                                {row.software || '-'}
                                            </div>
                                        </td>
                                        <td className="col-send-via">
                                            <span className="badge badge-secondary">{row.courier_send_via || '-'}</span>
                                        </td>
                                        <td className="col-courier-date">{formatDate(row.courier_date)}</td>
                                        <td className="col-tracking-id">
                                            <div className="courier-cell-code" title={row.tracking_id || ''}>
                                                {row.tracking_id || '-'}
                                            </div>
                                        </td>
                                        <td className="col-courier-status">
                                            <span className={`badge ${
                                                row.courier_status === 'Reached' ? 'badge-success' :
                                                row.courier_status === 'Not Reached' ? 'badge-warning' :
                                                'badge-info'
                                            }`}>
                                                {row.courier_status || 'Pending'}
                                            </span>
                                        </td>
                                        <td className="col-approval-status">
                                            <span className={`badge ${
                                                row.activate_later ? 'badge-info' :
                                                row.approval_status === 'Approved' ? 'badge-success' :
                                                row.approval_status === 'Rejected' ? 'badge-danger' :
                                                'badge-warning'
                                            }`}>
                                                {row.recipient_verification_status === 'Pending'
                                                    ? 'Awaiting Recipient Verification'
                                                    : row.recipient_verification_status === 'Rejected'
                                                        ? 'Recipient Verification Rejected'
                                                        : row.activate_later
                                                            ? 'Activate Later'
                                                            : (row.requires_customer_verification && row.approval_status === 'Pending Approval'
                                                                ? 'Pending Verification'
                                                                : (row.approval_status || 'Pending Approval'))}
                                            </span>
                                        </td>
                                        <td className="col-requested-by">
                                            <div className="courier-cell-wrap" title={row.requested_by_name || ''}>
                                                {row.requested_by_name || '-'}
                                            </div>
                                        </td>
                                        <td className="col-datetime">
                                            <span className="courier-datetime">{row.created_at ? formatDate(row.created_at) : '-'}</span>
                                        </td>
                                        
                                        {/* Action Icons (Horizontal) */}
                                        <td className="col-actions">
                                            <div className="courier-actions-cell">
                                                
                                                {/* View Icon */}
                                                <button
                                                    type="button"
                                                    className="courier-action-btn view"
                                                    title="View Details"
                                                    onClick={() => setViewTarget(row)}
                                                >
                                                    <Eye size={16} />
                                                </button>

                                                {/* Admin Approve Button (Visible for Admin when Pending) */}
                                                {canApprove && row.approval_status === 'Pending Approval' && !row.requires_customer_verification && (
                                                    <button
                                                        type="button"
                                                        className="courier-action-btn edit"
                                                        title="Approve Request"
                                                        onClick={() => setApproveTarget(row)}
                                                        style={{ color: '#10b981', borderColor: '#a7f3d0', background: '#ecfdf5' }}
                                                    >
                                                        <CheckCircle size={16} />
                                                    </button>
                                                )}

                                                {/* Admin Reject Button (Visible for Admin when Pending) */}
                                                {canApprove && row.approval_status === 'Pending Approval' && !row.requires_customer_verification && (
                                                    <button
                                                        type="button"
                                                        className="courier-action-btn delete"
                                                        title="Reject Request"
                                                        onClick={() => setRejectTarget(row)}
                                                    >
                                                        <XCircle size={16} />
                                                    </button>
                                                )}
                                                {canApprove && row.approval_status === 'Pending Approval' && row.requires_customer_verification && (
                                                    <button
                                                        type="button"
                                                        className="courier-action-btn view"
                                                        title="Review in My Verification Requests"
                                                        aria-label="Review this customer request in My Verification Requests"
                                                        onClick={() => navigate('/customer-management/my-verifications')}
                                                    >
                                                        <AlertCircle size={16} />
                                                    </button>
                                                )}

                                                {/* Courier Update Action Icon (Available ONLY for Approved requests) */}
                                                {row.approval_status === 'Approved' && (canEdit || canApprove) && (
                                                    <button
                                                        type="button"
                                                        className="courier-action-btn edit"
                                                        title="Courier Update"
                                                        onClick={() => setCourierUpdateTarget(row)}
                                                        style={{ color: '#2563eb', borderColor: '#bfdbfe', background: '#eff6ff' }}
                                                    >
                                                        <Truck size={16} />
                                                    </button>
                                                )}

                                                {/* Edit Icon (For pending, rejected, and approved requests) */}
                                                {row.activate_later && (canEdit || canApprove) && (
                                                    <button
                                                        type="button"
                                                        className="courier-action-btn edit"
                                                        title="Edit customer details and submit for verification"
                                                        onClick={() => setEditTarget(row)}
                                                    >
                                                        <Edit size={16} />
                                                    </button>
                                                )}
                                                {!row.activate_later && !['Pending', 'Rejected'].includes(row.recipient_verification_status) && (row.approval_status === 'Approved' ? canEdit || canApprove : canEdit || canAssignCustomerDevice) && !(
                                                    row.requires_customer_verification && row.approval_status === 'Rejected'
                                                ) && (
                                                    <button
                                                        type="button"
                                                        className="courier-action-btn edit"
                                                        title={canAssignCustomerDevice && !canEdit
                                                            ? 'Select device IMEI before approval'
                                                            : row.requires_customer_verification
                                                            ? 'Edit linked customer verification details'
                                                            : (row.approval_status === 'Approved' ? 'Edit and Resubmit for Approval' : 'Edit Request')}
                                                        onClick={() => setEditTarget(row)}
                                                    >
                                                        <Edit size={16} />
                                                    </button>
                                                )}

                                                {/* Delete Icon */}
                                                {canDelete && row.recipient_verification_status !== 'Pending' && (
                                                    <button
                                                        type="button"
                                                        className="courier-action-btn delete"
                                                        title="Delete Request"
                                                        onClick={() => setDeleteTarget(row)}
                                                    >
                                                        <Trash2 size={16} />
                                                    </button>
                                                )}

                                            </div>
                                        </td>
                                    </tr>
                                    );
                                })
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Pagination */}
                {requests.length > 0 && (
                    <Pagination
                        currentPage={page}
                        pageSize={pageSize}
                        totalItems={pagination.total}
                        onPageChange={setPage}
                        onPageSizeChange={updatePageSize}
                    />
                )}
            </div>

            {/* ======================================================
                MODALS
            ====================================================== */}

            {/* Create Courier Request Modal */}
            {showCreateModal && (
                <CourierModal
                    isOpen={showCreateModal}
                    onClose={() => setShowCreateModal(false)}
                    onSuccess={fetchRequests}
                />
            )}

            {/* Edit Courier Request Modal */}
            {editTarget && (
                <CourierModal
                    isOpen={Boolean(editTarget)}
                    editData={editTarget}
                    activateLaterEdit={Boolean(editTarget?.activate_later)}
                    onClose={() => setEditTarget(null)}
                    onSuccess={fetchRequests}
                />
            )}

            {/* Courier Update Modal */}
            {courierUpdateTarget && (
                <CourierUpdateModal
                    isOpen={Boolean(courierUpdateTarget)}
                    courierData={courierUpdateTarget}
                    onClose={() => setCourierUpdateTarget(null)}
                    onSuccess={fetchRequests}
                />
            )}

            {/* Record View Modal */}
            {viewTarget && (viewTarget.is_new_customer || viewTarget.new_customer_data) ? (
                <Modal
                    isOpen={Boolean(viewTarget)}
                    onClose={() => setViewTarget(null)}
                    title={`${viewTarget.is_new_customer ? 'New Customer' : viewTarget.courier_to_person || 'Courier'} Request (${viewTarget.request_code})`}
                    maxWidth="760px"
                >
                    {(() => {
                        let data = {};
                        try {
                            data = typeof viewTarget.new_customer_data === 'string'
                                ? JSON.parse(viewTarget.new_customer_data || '{}')
                                : (viewTarget.new_customer_data || {});
                        } catch (e) {
                            data = {};
                        }
                        const paymentData = data.payment_workflow || data;
                        const hasCustomerWorkflow = Boolean(viewTarget.is_new_customer || data.step1?.username);
                        const s1 = data.step1 || {};
                        const s2 = data.step2 || {};
                        const s3 = data.step3 || {};
                        const s4 = paymentData.step4 || {};
                        const s5 = paymentData.step5 || {};
                        const replacementData = data.source === 'customer_vehicle_replacement'
                            ? (data.replacement || {})
                            : null;
                        const replacementTotalAmount = Number(replacementData?.replacement_total_amount || 0);
                        const replacementAmountPaid = Number(replacementData?.replacement_amount_paid || 0);
                        const replacementAmountPending = Number(
                            replacementData?.replacement_amount_pending
                            ?? Math.max(0, replacementTotalAmount - replacementAmountPaid)
                        );
                        const replacementInstallationDate = replacementData?.existing_installation_date
                            || viewTarget.replacement_installation_date;
                        const workflowInstallationDate = replacementData
                            ? replacementInstallationDate
                            : s3.installation_date;
                        const replacementPaymentStatus = replacementData?.replacement_payment_status
                            || (replacementTotalAmount <= 0
                                ? 'Not Paid'
                                : replacementAmountPaid >= replacementTotalAmount
                                    ? 'Paid'
                                    : replacementAmountPaid > 0
                                        ? 'Partially Paid'
                                        : 'Not Paid');
                        const hasTopLevelPaymentDetails = (
                            viewTarget.payment_amount !== null
                            && viewTarget.payment_amount !== undefined
                            && viewTarget.payment_amount !== ''
                        ) || Boolean(
                            viewTarget.payment_method
                            || viewTarget.payment_transaction_id
                            || viewTarget.payment_date
                            || viewTarget.payment_notes
                            || (viewTarget.payment_status && viewTarget.payment_status !== 'Pending')
                        );
                        const workflowVehicles = Array.isArray(data.vehicles) && data.vehicles.length
                            ? data.vehicles
                            : (data.step2 ? [data.step2] : []);
                        const getMasterName = (list, id, labelKey) =>
                            list.find((item) => String(item.id) === String(id))?.[labelKey] || '-';
                        const platformName = getMasterName(viewMasterData.platforms, s1.platform_id, 'name');
                        const getInstallationPersonName = (vehicle) => {
                            const installation = vehicle.installation || {};
                            const type = installation.installation_person_type || s3.installation_person_type || '';
                            const id = installation.installation_person_id || s3.installation_person_id;
                            if (type === 'Technician') return getMasterName(viewMasterData.technicians, id, 'technician_name');
                            if (['Onsite Dealer', 'Offsite Dealer'].includes(type)) return getMasterName(viewMasterData.dealers, id, 'dealer_name');
                            return type || '-';
                        };
                        const getLeadClosureName = (vehicle) => {
                            const installation = vehicle.installation || {};
                            const type = installation.lead_closure_by_type || s3.lead_closure_by_type || 'ET Office';
                            const id = type === 'Technician'
                                ? (installation.lead_closure_by_technician_id || s3.lead_closure_by_technician_id)
                                : (installation.lead_closure_by_user_id || s3.lead_closure_by_user_id);
                            return type === 'Technician'
                                ? getMasterName(viewMasterData.technicians, id, 'technician_name')
                                : (viewMasterData.closureUsers.find((item) => String(item.id) === String(id))?.employee_name
                                    || viewMasterData.closureUsers.find((item) => String(item.id) === String(id))?.username
                                    || (replacementData ? viewTarget.requested_by_name : '')
                                    || '-');
                        };

                        return (
                            <div style={{ maxHeight: '75vh', overflowY: 'auto', paddingRight: '4px' }}>
                                <div className="alert alert-info mb-3 d-flex align-items-center justify-content-between">
                                    <div>
                                        <strong>{hasCustomerWorkflow ? 'NEW CUSTOMER REQUEST' : `${viewTarget.courier_to_person || 'Courier'} REQUEST`}</strong> &mdash; Approval Status: <span className="badge badge-warning">{viewTarget.approval_status}</span>
                                    </div>
                                    <div><strong>{viewTarget.request_code}</strong></div>
                                </div>

                                {/* Step 1: Customer Info */}
                                {hasCustomerWorkflow && <div className="card p-3 mb-3 border bg-light">
                                    <h6 className="font-weight-bold text-primary mb-2">1. CUSTOMER INFORMATION</h6>
                                    <div className="row g-2 small">
                                        <div className="col-md-6"><strong>Username:</strong> {s1.username || (viewTarget.activate_later ? 'Not added yet' : viewTarget.recipient_name || '-')}</div>
                                        <div className="col-md-6"><strong>Primary Mobile:</strong> {s1.primary_mobile_no || '-'}</div>
                                        <div className="col-md-6"><strong>Secondary Mobile:</strong> {s1.secondary_mobile_no || '-'}</div>
                                        <div className="col-md-6"><strong>Email:</strong> {s1.email || '-'}</div>
                                        <div className="col-md-6"><strong>Location:</strong> {s1.location || '-'}</div>
                                        <div className="col-md-6"><strong>Pincode:</strong> {s1.pincode || '-'}</div>
                                        <div className="col-md-6"><strong>Platform:</strong> {platformName}</div>
                                    </div>
                                </div>}

                                {/* Step 2: Vehicle Details */}
                                {hasCustomerWorkflow && workflowVehicles.length > 0 && (
                                    <div className="card p-3 mb-3 border bg-light">
                                        <h6 className="font-weight-bold text-primary mb-2">2. VEHICLE DETAILS</h6>
                                        {workflowVehicles.map((vehicle, index) => {
                                            const installation = vehicle.installation || {};
                                            const paymentPart1 = vehicle.payment_part1 || {};
                                            const paymentPart2 = vehicle.payment_part2 || {};
                                            const transactionEntries = Array.isArray(paymentPart1.transaction_entries)
                                                ? paymentPart1.transaction_entries
                                                : [];
                                            const totalSaleAmount = paymentPart1.total_sale_amount
                                                ?? (replacementData ? replacementTotalAmount : '0.00');
                                            const totalAmount = paymentPart2.total_amount
                                                ?? (replacementData ? replacementTotalAmount : (paymentPart1.total_sale_amount ?? '0.00'));
                                            const amountPaid = paymentPart2.amount_paid
                                                ?? (replacementData ? replacementAmountPaid : '0.00');
                                            const amountPending = paymentPart2.amount_pending
                                                ?? (replacementData ? replacementAmountPending : '0.00');
                                            const paymentStatus = paymentPart2.payment_status
                                                || (replacementData ? replacementPaymentStatus : '-');
                                            const installationType = installation.installation_person_type
                                                || s3.installation_person_type
                                                || (replacementData ? 'Direct' : '-');
                                            const installationDate = replacementData
                                                ? replacementInstallationDate
                                                : (installation.installation_date || s3.installation_date);
                                            return (
                                                <div key={`vehicle-${index}`} className="border-bottom pb-3 mb-3">
                                                    <strong>Vehicle {index + 1}</strong>
                                                    <div className="row g-2 small mt-1">
                                                        <div className="col-md-6"><strong>Vehicle No:</strong> {vehicle.vehicle_no || '-'}</div>
                                                        <div className="col-md-6"><strong>Vehicle Type:</strong> {getMasterName(viewMasterData.vehicleTypes, vehicle.vehicle_type_id, 'name')}</div>
                                                        <div className="col-md-6"><strong>Device Model:</strong> {getMasterName(viewMasterData.deviceModels, vehicle.device_model_id, 'name')}</div>
                                                        <div className="col-md-6"><strong>IMEI No:</strong> {vehicle.imei_no || '-'}</div>
                                                        <div className="col-md-6"><strong>SIM 1:</strong> {vehicle.sim_no_1 || '-'}</div>
                                                        <div className="col-md-6"><strong>SIM 2:</strong> {vehicle.sim_no_2 || '-'}</div>
                                                        <div className="col-md-6"><strong>Validity:</strong> {getMasterName(viewMasterData.validities, vehicle.validity_id, 'months') !== '-' ? `${getMasterName(viewMasterData.validities, vehicle.validity_id, 'months')} Months` : '-'}</div>
                                                        <div className="col-md-6"><strong>Installation Type:</strong> {installationType}</div>
                                                        <div className="col-md-6"><strong>Installation Person:</strong> {getInstallationPersonName(vehicle)}</div>
                                                        <div className="col-md-6"><strong>Lead Closure By:</strong> {getLeadClosureName(vehicle)}</div>
                                                        <div className="col-md-6"><strong>Installation Date:</strong> {installationDate ? formatDate(installationDate) : '-'}</div>
                                                        <div className="col-md-6"><strong>Total Sale Amount:</strong> ₹{totalSaleAmount}</div>
                                                        <div className="col-md-6"><strong>Total Amount:</strong> ₹{totalAmount}</div>
                                                        <div className="col-md-6"><strong>Amount Paid:</strong> ₹{amountPaid}</div>
                                                        <div className="col-md-6"><strong>Amount Pending:</strong> ₹{amountPending}</div>
                                                        <div className="col-md-6"><strong>Payment Status:</strong> {paymentStatus}</div>
                                                        <div className="col-md-6"><strong>Device Charge:</strong> ₹{paymentPart2.device_charge ?? '0.00'}</div>
                                                        <div className="col-md-6"><strong>Software Charge:</strong> ₹{paymentPart2.software_charge ?? '0.00'}</div>
                                                        <div className="col-md-6"><strong>Technician Charge:</strong> ₹{paymentPart2.technician_charge ?? '0.00'}</div>
                                                        <div className="col-md-6"><strong>SIM Charge:</strong> ₹{paymentPart2.sim_charge ?? '0.00'}</div>
                                                        <div className="col-md-6"><strong>Courier Charge:</strong> ₹{paymentPart2.courier_charge ?? '0.00'}</div>
                                                        {transactionEntries.map((entry, entryIndex) => (
                                                            <div className="col-md-12" key={`transaction-${index}-${entryIndex}`}>
                                                                <strong>Transaction {entryIndex + 1}:</strong>{' '}
                                                                {entry.transaction_id || 'Cash / No Transaction ID'} · {entry.payment_mode || '-'} · ₹{entry.amount ?? '0.00'} · {entry.payment_date ? formatDate(entry.payment_date) : '-'}
                                                            </div>
                                                        ))}
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}

                                {/* Step 3: Installation Details */}
                                {hasCustomerWorkflow && (s3.installation_person_type || s3.installation_date || replacementData) && (
                                    <div className="card p-3 mb-3 border bg-light">
                                        <h6 className="font-weight-bold text-primary mb-2">3. INSTALLATION DETAILS</h6>
                                        <div className="row g-2 small">
                                            <div className="col-md-6"><strong>Installation Type:</strong> {s3.installation_person_type || (replacementData ? 'Direct' : '-')}</div>
                                            <div className="col-md-6"><strong>Installation Date:</strong> {workflowInstallationDate ? formatDate(workflowInstallationDate) : '-'}</div>
                                        </div>
                                    </div>
                                )}

                                {/* Step 4 & 5: Payment Details */}
                                {(s4.totalSaleAmount || s5.totalAmount || s5.amountPaid || s4.paymentMode) && (
                                    <div className="card p-3 mb-3 border bg-light">
                                        <h6 className="font-weight-bold text-primary mb-2">4. PAYMENT DETAILS</h6>
                                        <div className="row g-2 small">
                                            <div className="col-md-4"><strong>Total Sale Amount:</strong> ₹{s4.totalSaleAmount || '0.00'}</div>
                                            <div className="col-md-4"><strong>Total Amount:</strong> ₹{s5.totalAmount || s4.totalSaleAmount || '0.00'}</div>
                                            <div className="col-md-4"><strong>Amount Paid:</strong> ₹{s5.amountPaid || '0.00'}</div>
                                            <div className="col-md-4"><strong>Amount Pending:</strong> ₹{s5.amountPending || '0.00'}</div>
                                            <div className="col-md-4"><strong>Payment Status:</strong> {s5.paymentStatus || '-'}</div>
                                            <div className="col-md-4"><strong>Payment Mode:</strong> {s4.paymentMode || s5.paymentMode || '-'}</div>
                                            <div className="col-md-4"><strong>Transaction ID:</strong> {s4.transactionId || s5.transactionId || '-'}</div>
                                            <div className="col-md-4"><strong>Device Charge:</strong> ₹{s5.deviceCharge || '0.00'}</div>
                                            <div className="col-md-4"><strong>Software Charge:</strong> ₹{s5.softwareCharge || '0.00'}</div>
                                            <div className="col-md-4"><strong>Technician Charge:</strong> ₹{s5.technicianCharge || '0.00'}</div>
                                            <div className="col-md-4"><strong>SIM Charge:</strong> ₹{s5.simCharge || '0.00'}</div>
                                            <div className="col-md-4"><strong>Courier Charge:</strong> ₹{s5.courierCharge || '0.00'}</div>
                                        </div>
                                    </div>
                                )}

                                <div className="card p-3 mb-3 border bg-light">
                                    <h6 className="font-weight-bold text-primary mb-2">DELIVERY ADDRESS</h6>
                                    <div className="row g-2 small">
                                        <div className="col-md-6"><strong>Recipient:</strong> {viewTarget.delivery_recipient_name || '-'}</div>
                                        <div className="col-md-6"><strong>Mobile:</strong> {viewTarget.delivery_mobile_no || '-'}</div>
                                        <div className="col-md-6"><strong>Address Line 1:</strong> {viewTarget.delivery_address_line1 || '-'}</div>
                                        <div className="col-md-6"><strong>Address Line 2:</strong> {viewTarget.delivery_address_line2 || '-'}</div>
                                        <div className="col-md-6"><strong>City:</strong> {viewTarget.delivery_city || '-'}</div>
                                        <div className="col-md-6"><strong>District:</strong> {viewTarget.delivery_district || '-'}</div>
                                        <div className="col-md-6"><strong>State:</strong> {viewTarget.delivery_state || '-'}</div>
                                        <div className="col-md-6"><strong>PIN Code:</strong> {viewTarget.delivery_pincode || '-'}</div>
                                        <div className="col-md-12"><strong>Delivery Notes:</strong> {viewTarget.delivery_notes || '-'}</div>
                                    </div>
                                </div>

                                {hasTopLevelPaymentDetails && <div className="card p-3 mb-3 border bg-light">
                                    <h6 className="font-weight-bold text-primary mb-2">PAYMENT DETAILS</h6>
                                    <div className="row g-2 small">
                                        <div className="col-md-4"><strong>Amount:</strong> {viewTarget.payment_amount === null ? '-' : `₹${viewTarget.payment_amount}`}</div>
                                        <div className="col-md-4"><strong>Status:</strong> {viewTarget.payment_status || 'Pending'}</div>
                                        <div className="col-md-4"><strong>Method:</strong> {viewTarget.payment_method || '-'}</div>
                                        <div className="col-md-4"><strong>Reference:</strong> {viewTarget.payment_transaction_id || '-'}</div>
                                        <div className="col-md-4"><strong>Payment Date:</strong> {viewTarget.payment_date ? formatDate(viewTarget.payment_date) : '-'}</div>
                                        <div className="col-md-12"><strong>Payment Notes:</strong> {viewTarget.payment_notes || '-'}</div>
                                    </div>
                                </div>}

                                {/* Courier & Allocation Details */}
                                <div className="card p-3 mb-3 border bg-light">
                                    <h6 className="font-weight-bold text-primary mb-2">5. COURIER &amp; ALLOCATION DETAILS</h6>
                                    <div className="row g-2 small">
                                        <div className="col-md-6"><strong>Asset Type:</strong> {getAssetTypeDisplay(viewTarget)}</div>
                                        <div className="col-md-6"><strong>Software:</strong> {viewTarget.software || '-'}</div>
                                        <div className="col-md-6"><strong>Device Model:</strong> {viewTarget.device_model || '-'}</div>
                                        <div className="col-md-6"><strong>Allocated IMEI:</strong> {viewTarget.imei_no || '-'}</div>
                                        <div className="col-md-6"><strong>SIM Type:</strong> {viewTarget.sim_type || '-'}</div>
                                        <div className="col-md-6"><strong>Allocated SIM No:</strong> {viewTarget.sim_no || '-'}</div>
                                        <div className="col-md-6"><strong>Courier Date:</strong> {formatDate(viewTarget.courier_date)}</div>
                                        <div className="col-md-6"><strong>Tracking ID:</strong> {viewTarget.tracking_id || '-'}</div>
                                        <div className="col-md-6"><strong>Send Via:</strong> {viewTarget.courier_send_via || '-'}</div>
                                        <div className="col-md-6"><strong>Courier Status:</strong> {viewTarget.courier_status || '-'}</div>
                                        <div className="col-md-6"><strong>Requested By:</strong> {viewTarget.requested_by_name || '-'}</div>
                                        <div className="col-md-6"><strong>Date Created:</strong> {viewTarget.created_at ? formatDate(viewTarget.created_at) : '-'}</div>
                                        <div className="col-md-12 mt-2"><strong>Notes:</strong> {viewTarget.notes || '-'}</div>
                                    </div>
                                </div>

                                <div className="d-flex justify-content-end mt-3">
                                    <button className="btn btn-secondary" onClick={() => setViewTarget(null)}>
                                        Close
                                    </button>
                                </div>
                            </div>
                        );
                    })()}
                </Modal>
            ) : viewTarget ? (
                <RecordViewModal
                    isOpen={Boolean(viewTarget)}
                    onClose={() => setViewTarget(null)}
                    title={`Courier Request Details (${viewTarget.request_code})`}
                    record={viewTarget}
                    fields={[
                        { label: 'Request ID', key: 'request_code' },
                        { label: 'Courier To Person', key: 'courier_to_person' },
                        { label: 'Recipient Name', key: 'recipient_name', format: (val, r) => val || r.dealer_name || r.technician_name || '-' },
                        { label: 'Recipient Status', key: 'recipient_status', format: (val, r) => val || r.dealer_status || '-' },
                        { label: 'Asset Type', key: 'asset_type', format: (val, r) => getAssetTypeDisplay(r) },
                        { label: 'Device Model', key: 'device_model' },
                        { label: 'IMEI No', key: 'imei_no' },
                        { label: 'SIM Type', key: 'sim_type' },
                        { label: 'SIM No', key: 'sim_no' },
                        { label: 'Software', key: 'software' },
                        { label: 'Request Date', key: 'request_date', format: formatDate },
                        { label: 'Courier Date', key: 'courier_date', format: formatDate },
                        { label: 'Delivery Recipient', key: 'delivery_recipient_name' },
                        { label: 'Delivery Mobile', key: 'delivery_mobile_no' },
                        { label: 'Delivery Address Line 1', key: 'delivery_address_line1' },
                        { label: 'Delivery Address Line 2', key: 'delivery_address_line2' },
                        { label: 'Delivery City', key: 'delivery_city' },
                        { label: 'Delivery District', key: 'delivery_district' },
                        { label: 'Delivery State', key: 'delivery_state' },
                        { label: 'Delivery PIN Code', key: 'delivery_pincode' },
                        { label: 'Delivery Notes', key: 'delivery_notes' },
                        { label: 'Payment Amount', key: 'payment_amount', format: (val) => val === null || val === undefined ? '-' : `₹${val}` },
                        { label: 'Payment Status', key: 'payment_status' },
                        { label: 'Payment Method', key: 'payment_method' },
                        { label: 'Payment Reference', key: 'payment_transaction_id' },
                        { label: 'Payment Date', key: 'payment_date', format: formatDate },
                        { label: 'Payment Notes', key: 'payment_notes' },
                        { label: 'Tracking ID', key: 'tracking_id' },
                        { label: 'Courier Send Via', key: 'courier_send_via' },
                        { label: 'Courier Status', key: 'courier_status' },
                        { label: 'Courier Reason', key: 'courier_reason' },
                        { label: 'Approval Status', key: 'approval_status' },
                        { label: 'Recipient Verification Status', key: 'recipient_verification_status' },
                        { label: 'Recipient Verified At', key: 'recipient_verified_at', format: formatDate },
                        { label: 'Requested By', key: 'requested_by_name' },
                        { label: 'Date & Time Created', key: 'created_at', format: formatDate },
                        { label: 'Notes', key: 'notes' }
                    ]}
                />
            ) : null}

            {/* Approve Confirmation Modal */}
            {approveTarget && (
                <Modal
                    isOpen={Boolean(approveTarget)}
                    onClose={() => setApproveTarget(null)}
                    title="Approve Courier Request"
                >
                    <div style={{ padding: '0.5rem' }}>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', color: 'var(--success-color)', marginBottom: '1rem' }}>
                            <CheckCircle size={24} />
                            <h4 style={{ margin: 0 }}>Confirm Approval</h4>
                        </div>
                        <p style={{ marginBottom: '0.5rem' }}>
                            Are you sure you want to approve Courier Request <strong>{approveTarget.request_code}</strong> for {approveTarget.is_new_customer ? 'NEW CUSTOMER' : (approveTarget.courier_to_person || 'Dealer')} <strong>{approveTarget.recipient_name || approveTarget.dealer_name || approveTarget.technician_name}</strong>?
                        </p>
                        <p style={{ fontSize: '0.85rem', color: 'var(--text-secondary)', marginBottom: '1.5rem' }}>
                            {approveTarget.courier_to_person === 'Dealer' || approveTarget.courier_to_person === 'Technician'
                                ? `This approves the shipment only. The reserved Device (${approveTarget.imei_no || 'N/A'}) / SIM (${approveTarget.sim_no || 'N/A'}) will be allocated to the ${approveTarget.courier_to_person} only after it is marked Reached and recipient verification is approved.`
                                : approveTarget.is_new_customer
                                ? `Approving will create the customer record (${approveTarget.recipient_name}), link their vehicle/installation/payment details, finalize the Device (${approveTarget.imei_no || 'N/A'}) / SIM (${approveTarget.sim_no || 'N/A'}) allocation, and approve this courier request.`
                                : `Approving will permanently allocate the reserved Device (${approveTarget.imei_no || 'N/A'}) / SIM (${approveTarget.sim_no || 'N/A'}) to the selected ${approveTarget.courier_to_person || 'Dealer'} and update their stock count.`}
                        </p>
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '0.75rem' }}>
                            <button className="btn btn-outline" onClick={() => setApproveTarget(null)} disabled={processing}>
                                Cancel
                            </button>
                            <button className="btn btn-success" onClick={handleConfirmApprove} disabled={processing}>
                                {processing ? 'Approving...' : 'Confirm Approve'}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}

            {/* Reject Confirmation Modal */}
            {rejectTarget && (
                <Modal
                    isOpen={Boolean(rejectTarget)}
                    onClose={() => setRejectTarget(null)}
                    title="Reject Courier Request"
                >
                    <div style={{ padding: '0.5rem' }}>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', color: 'var(--danger-color)', marginBottom: '1rem' }}>
                            <XCircle size={24} />
                            <h4 style={{ margin: 0 }}>Confirm Rejection</h4>
                        </div>
                        <p style={{ marginBottom: '0.5rem' }}>
                            Are you sure you want to reject Courier Request <strong>{rejectTarget.request_code}</strong>?
                        </p>
                        <p style={{ fontSize: '0.85rem', color: 'var(--text-secondary)', marginBottom: '1.5rem' }}>
                            Rejecting will release the reserved stock (IMEI: {rejectTarget.imei_no || 'N/A'}, SIM: {rejectTarget.sim_no || 'N/A'}) and make it Available again for future allocations.
                        </p>
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '0.75rem' }}>
                            <button className="btn btn-outline" onClick={() => setRejectTarget(null)} disabled={processing}>
                                Cancel
                            </button>
                            <button className="btn btn-danger" onClick={handleConfirmReject} disabled={processing}>
                                {processing ? 'Rejecting...' : 'Confirm Reject'}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}

            {/* Delete Confirmation Modal */}
            {deleteTarget && (
                <Modal
                    isOpen={Boolean(deleteTarget)}
                    onClose={() => setDeleteTarget(null)}
                    title="Delete Courier Request"
                >
                    <div style={{ padding: '0.5rem' }}>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', color: 'var(--danger-color)', marginBottom: '1rem' }}>
                            <AlertCircle size={24} />
                            <h4 style={{ margin: 0 }}>Confirm Delete</h4>
                        </div>
                        <p style={{ marginBottom: '0.5rem' }}>
                            Are you sure you want to delete Courier Request <strong>{deleteTarget.request_code}</strong>?
                        </p>
                        {deleteTarget.approval_status === 'Pending Approval' && (
                            <p style={{ fontSize: '0.85rem', color: 'var(--warning-color)', marginBottom: '1.5rem' }}>
                                Deleting this pending request will release the reserved asset back to Available stock.
                            </p>
                        )}
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '0.75rem' }}>
                            <button className="btn btn-outline" onClick={() => setDeleteTarget(null)} disabled={processing}>
                                Cancel
                            </button>
                            <button className="btn btn-danger" onClick={handleConfirmDelete} disabled={processing}>
                                {processing ? 'Deleting...' : 'Confirm Delete'}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}

        </div>
    );
};

export default CourierPage;
