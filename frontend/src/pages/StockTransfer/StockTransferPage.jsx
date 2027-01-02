import { useState, useCallback, useEffect, useRef } from 'react';
import { ArrowLeftRight, Eye, Edit, Trash2, Search, RotateCcw } from 'lucide-react';
import api from '../../services/api';
import Pagination from '../../components/Pagination/Pagination';
import DateInput from '../../components/DateInput';
import { useAuth } from '../../context/AuthContext';
import { showGlobalError } from '../../context/ErrorContext';
import { fetchAllPaginatedRecords } from '../../utils/fetchAllPaginatedRecords';
import { formatDate, getTodayDate } from '../../utils/date';
import RecordViewModal from '../../components/RecordViewModal/RecordViewModal';
import Modal from '../../components/Modal/Modal';

const emptyFilters = () => ({
    search: '',
    fromOwner: '',
    fromOwnerType: '',
    toOwner: '',
    dateFrom: '',
    dateTo: ''
});

const StockTransferPage = () => {
    const { hasPermission, permissions } = useAuth();

    // --------------------------------------------------
    // TABLE STATE
    // --------------------------------------------------
    const [transfers, setTransfers]       = useState([]);
    const [loading, setLoading]           = useState(true);
    const [filters, setFilters]           = useState(emptyFilters());
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [pagination, setPagination] = useState({ total: 0, page: 1, page_size: 10, total_pages: 1 });
    const latestFetchId = useRef(0);

    // --------------------------------------------------
    // MODAL STATE
    // --------------------------------------------------
    const [showModal, setShowModal]       = useState(false);
    const [saving, setSaving]             = useState(false);

    const [searchQuery, setSearchQuery]   = useState('');
    const [searching, setSearching]       = useState(false);
    const [foundAsset, setFoundAsset]     = useState(null);
    const [foundAssets, setFoundAssets]   = useState([]);
    const [selectedAssetKeys, setSelectedAssetKeys] = useState([]);

    const [assetChecked, setAssetChecked] = useState(false);
    const [toOwnerType, setToOwnerType]   = useState('');
    const [toOwnerList, setToOwnerList]   = useState([]);
    const [toOwnerId, setToOwnerId]       = useState('');
    const [transferDate, setTransferDate] = useState(getTodayDate);
    const [loadingOwners, setLoadingOwners] = useState(false);

    // --------------------------------------------------
    // ROW ACTIONS STATE
    // --------------------------------------------------
    const [viewTarget, setViewTarget]     = useState(null);
    const [editTarget, setEditTarget]     = useState(null);
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [editNotes, setEditNotes]       = useState('');

    const handleDeleteTransfer = async () => {
        if (!deleteTarget) return;
        setSaving(true);
        try {
            const res = await api.post('/stock_transfer/delete.php', { id: deleteTarget.id });
            if (res.data?.success) {
                setDeleteTarget(null);
                fetchTransfers();
            } else {
                showGlobalError(res.data?.message || 'Failed to delete transfer');
            }
        } catch (err) {
            showGlobalError(err.response?.data?.message || 'Error deleting transfer');
        } finally {
            setSaving(false);
        }
    };

    const handleSaveEdit = async () => {
        if (!editTarget || !editTarget.transfer_date) return;
        setSaving(true);
        try {
            const res = await api.post('/stock_transfer/update.php', { 
                id: editTarget.id,
                transfer_date: editTarget.transfer_date,
                notes: editNotes
            });
            if (res.data?.success) {
                setEditTarget(null);
                fetchTransfers();
            } else {
                showGlobalError(res.data?.message || 'Failed to update transfer');
            }
        } catch (err) {
            showGlobalError(err.response?.data?.message || 'Error updating transfer');
        } finally {
            setSaving(false);
        }
    };

    // --------------------------------------------------
    // FETCH TRANSFERS
    // --------------------------------------------------
    const fetchTransfers = useCallback(async () => {
        const fetchId = ++latestFetchId.current;
        setLoading(true);
        try {
            const params = new URLSearchParams();
            if (filters.search)        params.append('search',          filters.search);
            if (filters.fromOwner)    params.append('from_owner',      filters.fromOwner);
            if (filters.fromOwnerType) params.append('from_owner_type', filters.fromOwnerType);
            if (filters.toOwner)       params.append('to_owner',        filters.toOwner);
            if (filters.dateFrom)      params.append('date_from',       filters.dateFrom);
            if (filters.dateTo)        params.append('date_to',         filters.dateTo);
            params.append('page', page);
            params.append('page_size', pageSize);

            const res = await api.get(`/stock_transfer/list.php?${params.toString()}`, { skipGlobalError: true });
            if (fetchId !== latestFetchId.current) return;
            if (res.data?.success) {
                setTransfers(res.data.data?.transfers || []);
                const nextPagination = res.data.data?.pagination || { total: 0, page, page_size: pageSize, total_pages: 1 };
                setPagination(nextPagination);
                if (page > nextPagination.total_pages) setPage(nextPagination.total_pages);
            }
        } catch (err) {
            if (fetchId === latestFetchId.current) {
                console.error('Failed to fetch transfers', err);
            }
        } finally {
            if (fetchId === latestFetchId.current) setLoading(false);
        }
    }, [filters, page, pageSize]);

    useEffect(() => { fetchTransfers(); }, [fetchTransfers]);

    const updateFilters = (updater) => {
        setFilters((current) => (typeof updater === 'function' ? updater(current) : updater));
        setPage(1);
    };

    const updatePageSize = (nextPageSize) => {
        setPageSize(nextPageSize);
        setPage(1);
    };

    // --------------------------------------------------
    // SEARCH ASSET
    // --------------------------------------------------
    const handleSearchAsset = async () => {
        const queries = [...new Set(searchQuery
            .split(/[\n,\s]+/)
            .map((value) => value.trim())
            .filter(Boolean))];
        if (queries.length === 0) {
            showGlobalError('Please enter one or more IMEI or SIM numbers to search.');
            return;
        }
        setSearching(true);
        setFoundAsset(null);
        setFoundAssets([]);
        setSelectedAssetKeys([]);
        setAssetChecked(false);
        setToOwnerType('');
        setToOwnerId('');
        setToOwnerList([]);
        try {
            const results = await Promise.all(queries.map(async (query) => {
                try {
                    const res = await api.get(
                        `/stock_transfer/search_asset.php?query=${encodeURIComponent(query)}`,
                        { skipGlobalError: true }
                    );
                    return res.data?.success ? res.data.data?.asset : null;
                } catch {
                    return null;
                }
            }));
            const assets = results.filter(Boolean);
            if (assets.length === 0) {
                showGlobalError('No valid allocated devices or SIMs found.');
                return;
            }
            setFoundAssets(assets);
            setFoundAsset(assets[0]);
            setSelectedAssetKeys(assets.map((asset) => `${asset.asset_type}-${asset.device_id || asset.sim_id}`));
            setAssetChecked(true);
        } catch (err) {
            showGlobalError(
                err.response?.data?.message || err.message || 'Device/SIM not found.'
            );
        } finally {
            setSearching(false);
        }
    };

    // --------------------------------------------------
    // LOAD OWNER LIST
    // --------------------------------------------------
    const loadOwnerList = async (type) => {
        if (!type) { setToOwnerList([]); setToOwnerId(''); return; }
        setLoadingOwners(true);
        setToOwnerId('');
        try {
            if (type === 'technician') {
                const list = await api.get('/technicians/list.php?for_lookup=1&active_only=1', { skipGlobalError: true })
                    .then((res) => res.data?.data?.technicians || []);
                setToOwnerList(list.map(t => ({ id: t.id, name: t.technician_name })));
            } else {
                const list = await fetchAllPaginatedRecords(
                    '/dealers/list.php?active_only=1',
                    'dealers',
                    { skipGlobalError: true }
                );
                setToOwnerList(
                    list.map(d => ({ id: d.id, name: d.dealer_name }))
                );
            }
        } catch (err) {
            console.error('Failed to load owners', err);
        } finally {
            setLoadingOwners(false);
        }
    };

    const handleToOwnerTypeChange = (type) => {
        setToOwnerType(type);
        loadOwnerList(type);
    };

    // --------------------------------------------------
    // SAVE TRANSFER
    // --------------------------------------------------
    const handleSaveTransfer = async () => {
        const selectedAssets = foundAssets.filter((asset) =>
            selectedAssetKeys.includes(`${asset.asset_type}-${asset.device_id || asset.sim_id}`)
        );
        if (selectedAssets.length === 0) {
            showGlobalError('Please search and select at least one asset.');
            return;
        }
        if (!toOwnerType) {
            showGlobalError('Please select the Transfer To type (Technician or Dealer).');
            return;
        }
        if (!toOwnerId) {
            showGlobalError('Please select the new owner.');
            return;
        }
        if (!transferDate) {
            showGlobalError('Please select a transfer date.');
            return;
        }
        const sameOwnerAsset = selectedAssets.find((asset) =>
            asset.owner_type === toOwnerType && String(asset.owner_id) === String(toOwnerId)
        );
        if (sameOwnerAsset) {
            showGlobalError('New owner must be different from the selected assets current owner.');
            return;
        }

        setSaving(true);
        try {
            const payload = {
                to_owner_type:   toOwnerType,
                to_owner_id:     parseInt(toOwnerId),
                transfer_date:   transferDate,
                asset_checked:   true,
                transfers: selectedAssets.map((asset) => ({
                    allocation_id: asset.allocation_id,
                    asset_type: asset.asset_type,
                    device_id: asset.device_id,
                    sim_id: asset.sim_id,
                    from_owner_type: asset.owner_type,
                    from_owner_id: asset.owner_id
                }))
            };

            const res = await api.post('/stock_transfer/create.php', payload, { skipGlobalError: true });
            if (res.data?.success) {
                closeModal();
                fetchTransfers();
            } else {
                showGlobalError(res.data?.message || 'Failed to transfer asset.');
            }
        } catch (err) {
            showGlobalError(
                err.response?.data?.message || err.message || 'Failed to transfer asset.'
            );
        } finally {
            setSaving(false);
        }
    };

    // --------------------------------------------------
    // MODAL HELPERS
    // --------------------------------------------------
    const openModal = () => {
        setShowModal(true);
        setSearchQuery('');
        setFoundAsset(null);
        setFoundAssets([]);
        setSelectedAssetKeys([]);
        setAssetChecked(false);
        setToOwnerType('');
        setToOwnerId('');
        setToOwnerList([]);
        setTransferDate(getTodayDate());
    };

    const closeModal = () => { setShowModal(false); };

    const canDoTransfer = hasPermission('stock_transfer.add');

    // --------------------------------------------------
    // RENDER
    // --------------------------------------------------
    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Stock Transfer</h2>
                    <p className="page-subtitle">Transfer devices and SIMs between stock owners.</p>
                </div>
                <div className="header-actions">
                    {canDoTransfer && (
                        <button className="btn btn-primary" onClick={openModal}>
                            <ArrowLeftRight size={16} /> Stock Transfer
                        </button>
                    )}
                </div>
            </div>

            {/* ---- FILTERS + TABLE ---- */}
            <div className="card">
                <div className="table-filter-card">
                    <div className="table-filter-grid">

                        <div className="filter-group">
                            <label className="filter-label">Original Owner</label>
                            <input
                                className="form-control filter-input"
                                placeholder="Original owner..."
                                value={filters.fromOwner}
                                onChange={e => updateFilters(f => ({ ...f, fromOwner: e.target.value }))}
                            />
                        </div>

                        <div className="filter-group">
                            <label className="filter-label">Search (Owner / IMEI / SIM)</label>
                            <div className="search-input-wrapper">
                                <Search size={16} className="search-icon" />
                                <input
                                    className="form-control filter-input has-icon table-filter-search"
                                    placeholder="Search..."
                                    value={filters.search}
                                    onChange={e => updateFilters(f => ({ ...f, search: e.target.value }))}
                                />
                            </div>
                        </div>

                        <div className="filter-group">
                            <label className="filter-label">Original Owner Type</label>
                            <select
                                className="form-control filter-input"
                                value={filters.fromOwnerType}
                                onChange={e => updateFilters(f => ({ ...f, fromOwnerType: e.target.value }))}
                            >
                                <option value="">All</option>
                                <option value="technician">Technician</option>
                                <option value="dealer">Dealer</option>
                            </select>
                        </div>

                        <div className="filter-group">
                            <label className="filter-label">Transfer To</label>
                            <input
                                className="form-control filter-input"
                                placeholder="Transferred to..."
                                value={filters.toOwner}
                                onChange={e => updateFilters(f => ({ ...f, toOwner: e.target.value }))}
                            />
                        </div>

                        <div className="filter-group">
                            <label className="filter-label">From Date</label>
                            <DateInput
                                className="form-control filter-input"
                                value={filters.dateFrom}
                                onChange={value => {
                                    if (filters.dateTo && value > filters.dateTo) {
                                        showGlobalError('From Date cannot be later than To Date.');
                                        return;
                                    }
                                    updateFilters(f => ({ ...f, dateFrom: value }));
                                }}
                            />
                        </div>

                        <div className="filter-group">
                            <label className="filter-label">To Date</label>
                            <DateInput
                                className="form-control filter-input"
                                value={filters.dateTo}
                                onChange={value => {
                                    if (filters.dateFrom && value && value < filters.dateFrom) {
                                        showGlobalError('From Date cannot be later than To Date.');
                                        return;
                                    }
                                    updateFilters(f => ({ ...f, dateTo: value }));
                                }}
                            />
                        </div>
                    </div>

                    <div className="table-filter-actions">
                        <button type="button" className="btn btn-primary table-filter-btn" onClick={fetchTransfers}>
                            <Search size={16} /> Search
                        </button>
                        <button
                            type="button"
                            className="btn btn-secondary table-filter-btn"
                            onMouseDown={(event) => event.preventDefault()}
                            onClick={() => updateFilters(emptyFilters())}
                        >
                            <RotateCcw size={16} /> Reset
                        </button>
                    </div>
                </div>

            {/* ---- TABLE ---- */}
                <div className="table-container">
                    <table>
                        <thead>
                            <tr>
                                {/* <th>#</th> */}
                                <th>Original Allocated Person</th>
                                <th>Owner Type</th>
                                <th>Device / IMEI No</th>
                                <th>SIM No</th>
                                <th>Transfer To</th>
                                <th>Transfer Date</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr>
                                    <td colSpan="8" className="text-center">Loading transfer records...</td>
                                </tr>
                            ) : transfers.length === 0 ? (
                                <tr>
                                    <td colSpan="8" className="text-center empty-state">
                                        No stock transfer records found.
                                    </td>
                                </tr>
                            ) : (
                                transfers.map((row, idx) => (
                                    <tr key={row.id}>
                                        {/* <td>{(page - 1) * pageSize + idx + 1}</td> */}
                                        <td className="truncate-cell" title={row.from_owner_name}>{row.from_owner_name || '-'}</td>
                                        <td>
                                            <span className={`badge ${row.from_owner_type === 'dealer' ? 'badge-info' : 'badge-warning'}`} style={{ textTransform: 'capitalize' }}>
                                                {row.from_owner_type || '-'}
                                            </span>
                                        </td>
                                        <td className="truncate-cell" title={row.imei_no}>{row.imei_no && row.imei_no !== '-' ? row.imei_no : '-'}</td>
                                        <td className="truncate-cell" title={row.sim_no}>{row.sim_no && row.sim_no !== '-' ? row.sim_no : '-'}</td>
                                        <td className="truncate-cell" title={row.to_owner_name}>{row.to_owner_name || '-'}</td>
                                        <td>{row.transfer_date ? formatDate(row.transfer_date) : '-'}</td>
                                        <td>
                                            <span className="badge badge-success">
                                                {row.new_status || 'Allocated'}
                                            </span>
                                        </td>
                                        <td>
                                            <div className="action-buttons">
                                                <button className="icon-btn view" title="View" onClick={() => setViewTarget(row)}><Eye size={16} /></button>
                                                {hasPermission('stock_transfer.edit') && (
                                                    <button className="icon-btn edit" title="Edit" onClick={() => { setEditTarget(row); setEditNotes(row.notes || ''); }}><Edit size={16} /></button>
                                                )}
                                                {Array.isArray(permissions) && permissions.includes('stock_transfer.delete') && (
                                                    <button className="icon-btn delete" title="Delete" onClick={() => setDeleteTarget(row)}><Trash2 size={16} /></button>
                                                )}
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
                    pageSize={pageSize}
                    totalItems={pagination.total}
                    onPageChange={setPage}
                    onPageSizeChange={updatePageSize}
                    itemName="transfer records"
                />
            </div>

            {/* ================================================================
                STOCK TRANSFER MODAL
            ================================================================ */}
            {showModal && (
                <div style={{
                    position: 'fixed',
                    inset: 0,
                    backgroundColor: 'rgba(0,0,0,0.5)',
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    zIndex: 9999,
                    overflowY: 'auto',
                    padding: '24px'
                }}>
                    <div style={{
                        backgroundColor: '#fff',
                        borderRadius: '12px',
                        padding: '32px 28px',
                        width: '100%',
                        maxWidth: '560px',
                        boxShadow: '0 8px 32px rgba(0,0,0,0.18)'
                    }}>
                        {/* Header */}
                        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: '24px' }}>
                            <h3 style={{ margin: 0, fontSize: '18px', fontWeight: 600, color: '#1e293b' }}>
                                Stock Transfer
                            </h3>
                            <button
                                type="button"
                                style={{ background: 'none', border: 'none', fontSize: '22px', cursor: 'pointer', color: '#94a3b8', lineHeight: 1 }}
                                onClick={closeModal}
                                disabled={saving}
                            >
                                &times;
                            </button>
                        </div>

                        {/* ---- SEARCH ASSET ---- */}
                        <div style={{ marginBottom: '20px' }}>
                            <label style={{ display: 'block', fontWeight: 600, marginBottom: '8px', color: '#374151', fontSize: '14px' }}>
                                Search Asset
                            </label>
                            <div style={{ display: 'flex', gap: '8px' }}>
                                <input
                                    className="form-control"
                                    placeholder="Enter one or multiple IMEI/SIM Nos (comma or newline separated)"
                                    value={searchQuery}
                                    onChange={e => setSearchQuery(e.target.value)}
                                    onKeyDown={e => { if (e.key === 'Enter') handleSearchAsset(); }}
                                    disabled={searching || saving}
                                    style={{ flex: 1 }}
                                />
                                <button
                                    type="button"
                                    className="btn btn-primary"
                                    onClick={handleSearchAsset}
                                    disabled={searching || saving}
                                    style={{ whiteSpace: 'nowrap' }}
                                >
                                    {searching ? 'Searching...' : 'Search'}
                                </button>
                            </div>
                        </div>

                        {/* ---- SEARCH RESULT ---- */}
                        {foundAssets.length > 1 && (
                            <div style={{
                                background: '#f8fafc',
                                border: '1px solid #e2e8f0',
                                borderRadius: '8px',
                                padding: '12px',
                                marginBottom: '20px'
                            }}>
                                <div style={{ fontWeight: 700, marginBottom: '10px', color: '#1e293b' }}>
                                    Select Assets ({selectedAssetKeys.length} selected)
                                </div>
                                {foundAssets.map((asset) => {
                                    const key = `${asset.asset_type}-${asset.device_id || asset.sim_id}`;
                                    return (
                                        <label key={key} style={{ display: 'flex', alignItems: 'center', gap: '8px', padding: '7px 4px', cursor: 'pointer' }}>
                                            <input
                                                type="checkbox"
                                                checked={selectedAssetKeys.includes(key)}
                                                onChange={(event) => {
                                                    setSelectedAssetKeys((current) =>
                                                        event.target.checked
                                                            ? [...current, key]
                                                            : current.filter((item) => item !== key)
                                                    );
                                                }}
                                                disabled={saving}
                                            />
                                            <span>
                                                {asset.asset_type === 'device' ? `IMEI: ${asset.imei_no}` : `SIM: ${asset.sim_no}`}
                                                {' - '}
                                                {asset.owner_name}
                                            </span>
                                        </label>
                                    );
                                })}
                            </div>
                        )}
                        {foundAsset && (
                            <div style={{
                                background: '#f8fafc',
                                border: '1px solid #e2e8f0',
                                borderRadius: '8px',
                                padding: '16px',
                                marginBottom: '20px'
                            }}>
                                <div style={{ fontWeight: 700, color: '#1e293b', marginBottom: '12px', fontSize: '14px' }}>
                                    {foundAsset.asset_type === 'device' ? 'Allocated Device' : 'Allocated SIM'}
                                </div>

                                <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '10px', fontSize: '13px' }}>
                                    {foundAsset.asset_type === 'device' ? (
                                        <>
                                            <div>
                                                <div style={{ color: '#64748b', marginBottom: '2px' }}>IMEI No</div>
                                                <div style={{ fontWeight: 600 }}>{foundAsset.imei_no}</div>
                                            </div>
                                            <div>
                                                <div style={{ color: '#64748b', marginBottom: '2px' }}>Device Model</div>
                                                <div style={{ fontWeight: 600 }}>{foundAsset.device_model}</div>
                                            </div>
                                        </>
                                    ) : (
                                        <div>
                                            <div style={{ color: '#64748b', marginBottom: '2px' }}>SIM No</div>
                                            <div style={{ fontWeight: 600 }}>{foundAsset.sim_no}</div>
                                        </div>
                                    )}
                                    <div>
                                        <div style={{ color: '#64748b', marginBottom: '2px' }}>Current Owner</div>
                                        <div style={{ fontWeight: 600 }}>{foundAsset.owner_name}</div>
                                    </div>
                                    <div>
                                        <div style={{ color: '#64748b', marginBottom: '2px' }}>Owner Type</div>
                                        <div style={{ fontWeight: 600, textTransform: 'capitalize' }}>{foundAsset.owner_type_display}</div>
                                    </div>
                                    <div>
                                        <div style={{ color: '#64748b', marginBottom: '2px' }}>Status</div>
                                        <div style={{ fontWeight: 600, color: '#16a34a' }}>{foundAsset.status}</div>
                                    </div>
                                </div>

                                {/* Asset checkbox */}
                                <div style={{ marginTop: '14px', display: 'flex', alignItems: 'center', gap: '8px' }}>
                                    <input
                                        type="checkbox"
                                        id="assetCheck"
                                        checked={assetChecked}
                                        onChange={e => setAssetChecked(e.target.checked)}
                                        disabled={saving}
                                        style={{ width: '16px', height: '16px', cursor: 'pointer' }}
                                    />
                                    <label htmlFor="assetCheck" style={{ cursor: 'pointer', fontSize: '13px', fontWeight: 500 }}>
                                        {foundAsset.asset_type === 'device' ? foundAsset.imei_no : foundAsset.sim_no}
                                    </label>
                                </div>
                            </div>
                        )}

                        {/* ---- TRANSFER TO ---- */}
                        {foundAsset && (
                            <>
                                <div style={{ marginBottom: '16px' }}>
                                    <label style={{ display: 'block', fontWeight: 600, marginBottom: '6px', color: '#374151', fontSize: '13px' }}>
                                        Transfer To Type
                                    </label>
                                    <select
                                        className="form-control"
                                        value={toOwnerType}
                                        onChange={e => handleToOwnerTypeChange(e.target.value)}
                                        disabled={saving}
                                    >
                                        <option value="">— Select Type —</option>
                                        <option value="technician">Technician</option>
                                        <option value="dealer">Dealer</option>
                                    </select>
                                </div>

                                {toOwnerType && (
                                    <div style={{ marginBottom: '16px' }}>
                                        <label style={{ display: 'block', fontWeight: 600, marginBottom: '6px', color: '#374151', fontSize: '13px' }}>
                                            Transfer To
                                        </label>
                                        <select
                                            className="form-control"
                                            value={toOwnerId}
                                            onChange={e => setToOwnerId(e.target.value)}
                                            disabled={saving || loadingOwners}
                                        >
                                            <option value="">
                                                {loadingOwners ? 'Loading...' : `— Select ${toOwnerType === 'technician' ? 'Technician' : 'Dealer'} —`}
                                            </option>
                                            {toOwnerList
                                                .filter(o => !(String(o.id) === String(foundAsset.owner_id) && toOwnerType === foundAsset.owner_type))
                                                .map(o => (
                                                    <option key={o.id} value={o.id}>{o.name}</option>
                                                ))
                                            }
                                        </select>
                                    </div>
                                )}

                                <div style={{ marginBottom: '20px' }}>
                                    <label style={{ display: 'block', fontWeight: 600, marginBottom: '6px', color: '#374151', fontSize: '13px' }}>
                                        Transfer Date
                                    </label>
                                    <DateInput
                                        className="form-control"
                                        value={transferDate}
                                        onChange={setTransferDate}
                                        disabled={saving}
                                        allowFuture
                                    />
                                </div>
                            </>
                        )}

                        {/* ---- BUTTONS ---- */}
                        <div style={{ display: 'flex', gap: '12px', justifyContent: 'flex-end', marginTop: '8px' }}>
                            <button
                                type="button"
                                className="btn btn-secondary"
                                onClick={closeModal}
                                disabled={saving}
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                className="btn btn-primary"
                                onClick={handleSaveTransfer}
                                disabled={saving || foundAssets.length === 0 || selectedAssetKeys.length === 0}
                            >
                                {saving ? 'Saving...' : 'Save Transfer'}
                            </button>
                        </div>
                    </div>
                </div>
            )}
            {/* ================================================================
                ACTION MODALS (VIEW, EDIT, DELETE)
            ================================================================ */}
            <RecordViewModal
                isOpen={Boolean(viewTarget)}
                onClose={() => setViewTarget(null)}
                title="Transfer Details"
                record={viewTarget}
                fields={[
                    { label: "Original Allocated Person", key: "from_owner_name" },
                    { label: "Owner Type", key: "from_owner_type", format: (val) => val ? val.charAt(0).toUpperCase() + val.slice(1) : '-' },
                    { label: "Device / IMEI No", key: "imei_no" },
                    { label: "SIM No", key: "sim_no" },
                    { label: "Transfer To", key: "to_owner_name" },
                    { label: "Transfer Date", key: "transfer_date", format: (val) => val ? formatDate(val) : '-' },
                    { label: "Status", key: "new_status", format: (val) => val || 'Allocated' },
                    { label: "Transferred By", key: "transferred_by" },
                    { label: "Notes", key: "notes" }
                ]}
            />

            <Modal
                isOpen={Boolean(deleteTarget)}
                onClose={() => setDeleteTarget(null)}
                title="Delete Stock Transfer"
                maxWidth="400px"
                footer={
                    <>
                        <button type="button" className="btn btn-outline" onClick={() => setDeleteTarget(null)} disabled={saving}>Cancel</button>
                        <button type="button" className="btn btn-danger" onClick={handleDeleteTransfer} disabled={saving}>{saving ? 'Deleting...' : 'Delete'}</button>
                    </>
                }
            >
                <p>Are you sure you want to delete this stock transfer?</p>
                {deleteTarget && (
                    <div style={{ marginTop: '10px', fontSize: '14px', color: '#64748b' }}>
                        <strong>{deleteTarget.imei_no !== '-' ? deleteTarget.imei_no : deleteTarget.sim_no}</strong> transferred to <strong>{deleteTarget.to_owner_name}</strong>
                    </div>
                )}
            </Modal>

            <Modal
                isOpen={Boolean(editTarget)}
                onClose={() => setEditTarget(null)}
                title="Edit Stock Transfer"
                maxWidth="500px"
                footer={
                    <>
                        <button type="button" className="btn btn-outline" onClick={() => setEditTarget(null)} disabled={saving}>Cancel</button>
                        <button type="button" className="btn btn-primary" onClick={handleSaveEdit} disabled={saving}>{saving ? 'Saving...' : 'Save Changes'}</button>
                    </>
                }
            >
                {editTarget && (
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '16px' }}>
                        <div className="form-group">
                            <label className="form-label">Transfer Date *</label>
                            <DateInput
                                className="form-control"
                                value={editTarget.transfer_date || ''}
                                onChange={value => setEditTarget({ ...editTarget, transfer_date: value })}
                                disabled={saving}
                                allowFuture
                            />
                        </div>
                        <div className="form-group">
                            <label className="form-label">Notes</label>
                            <textarea
                                className="form-control"
                                rows="3"
                                placeholder="Enter notes..."
                                value={editNotes}
                                onChange={e => setEditNotes(e.target.value)}
                                disabled={saving}
                            />
                        </div>
                    </div>
                )}
            </Modal>
        </div>
    );
};

export default StockTransferPage;
