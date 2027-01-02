import { useEffect, useState } from 'react';
import { Download } from 'lucide-react';
import api from '../../../services/api';
import { exportToExcel, exportToPDF } from '../../../utils/export';
import SearchableDropdown from '../../../components/SearchableDropdown/SearchableDropdown';
import { formatDate } from '../../../utils/date';
import Pagination from '../../../components/Pagination/Pagination';
import TableFilterBar, { emptyTableFilters } from '../../../components/TableFilterBar/TableFilterBar';
import { fetchAllPaginatedRecords } from '../../../utils/fetchAllPaginatedRecords';
import { useAuth } from '../../../context/AuthContext';

const tabs = [
    { key: 'dealer-sim', label: 'Dealer SIM Report', owner: 'Dealer', type: 'SIM' },
    { key: 'dealer-device', label: 'Dealer Device Report', owner: 'Dealer', type: 'Device' },
    { key: 'technician-assets', label: 'Technician SIM & Device Report', owner: 'Technician', type: 'Combined' }
];

const simStatusOptions = ['Available', 'Active', 'Renewed', 'Expired', 'Safe Custody', 'Deactive'];

const DealerReports = () => {
    const { hasPermission } = useAuth();
    const canExport = hasPermission('outward_reports.export');
    const [activeTab, setActiveTab] = useState('dealer-sim');
    const [owners, setOwners] = useState({ dealers: [], technicians: [] });
    const [deviceModels, setDeviceModels] = useState([]);
    const [simValidities, setSimValidities] = useState([]);
    const [simTypes, setSimTypes] = useState([]);
    const [selectedOwner, setSelectedOwner] = useState('');
    const [filters, setFilters] = useState(emptyTableFilters);
    const [reportData, setReportData] = useState([]);
    const [loading, setLoading] = useState(false);
    const [reportError, setReportError] = useState('');
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [totalItems, setTotalItems] = useState(0);
    const currentTab = tabs.find((tab) => tab.key === activeTab) || tabs[0];
    const isTechnicianAssets = activeTab === 'technician-assets';
    const isDealerSim = activeTab === 'dealer-sim';
    const isSim = currentTab.type === 'SIM';
    const ownerKey = currentTab.owner === 'Dealer' ? 'dealers' : 'technicians';
    const nameKey = currentTab.owner === 'Dealer' ? 'dealer_name' : 'technician_name';

    useEffect(() => {
        Promise.all([api.get('/dealers/list.php?for_lookup=1'), api.get('/technicians/list.php?for_lookup=1')])
            .then(([dealers, technicians]) =>
                setOwners({
                    dealers: dealers.data.data?.dealers || [],
                    technicians: technicians.data.data?.technicians || []
                })
            )
            .catch((error) => console.error('Failed to load report owners', error));
    }, []);

    useEffect(() => {
        Promise.all([
            fetchAllPaginatedRecords('/device_types/list.php', 'device_types').catch(() => []),
            fetchAllPaginatedRecords('/sim_validities/list.php', 'validities').catch(() => []),
            fetchAllPaginatedRecords('/sim_types/list.php', 'sim_types').catch(() => [])
        ]).then(([deviceTypes, validities, masterSimTypes]) => {
            setDeviceModels(deviceTypes
                .filter((type) => String(type.status || 'Active').trim().toLowerCase() === 'active')
                .map((type) => type.device_type));
            setSimValidities(validities
                .filter((validity) => String(validity.status || 'active').trim().toLowerCase() === 'active')
                .map((validity) => `${validity.months} Months`));
            setSimTypes(masterSimTypes.map((simType) => simType.sim_type));
        });
    }, []);

    useEffect(() => {
        const isSim = currentTab.type === 'SIM';
        const isTechnician = currentTab.owner === 'Technician';
        const endpoint = isTechnicianAssets
            ? '/reports/technician_assets.php'
            : isTechnician
            ? isSim
                ? '/reports/sim_technician.php'
                : '/reports/device_technician.php'
            : isSim
            ? '/reports/sim_dealer.php'
            : '/reports/device_dealer.php';
        const parameter = isTechnician ? 'technician_id' : 'dealer_id';
        const params = {
            [parameter]: selectedOwner,
            search: filters.search || '',
            date_from: filters.date_from || '',
            date_to: filters.date_to || '',
            sim_type: isSim || isTechnicianAssets ? filters.simType || '' : '',
            sim_validity: isSim || isTechnicianAssets ? (filters.simValidity || '').replace(/\D/g, '') : '',
            sim_status: isDealerSim ? filters.status || '' : '',
            device_model: isSim ? '' : filters.deviceModel || '',
            asset: isTechnicianAssets ? filters.asset || '' : '',
            page,
            page_size: pageSize
        };
        setReportError('');
        setLoading(true);
        api.get(endpoint, { params })
            .then((response) => {
                setReportData(response.data.data?.report || []);
                const nextTotalItems = Number(response.data.data?.pagination?.total || 0);
                setTotalItems(nextTotalItems);
                const totalPages = Math.max(1, Math.ceil(nextTotalItems / pageSize));
                if (page > totalPages) setPage(totalPages);
            })
            .catch((error) => {
                console.error('Failed to load allocation report', error);
                setReportError(error.response?.data?.message || 'Failed to load allocation report.');
                setReportData([]);
                setTotalItems(0);
            })
            .finally(() => setLoading(false));
    }, [activeTab, selectedOwner, currentTab, isTechnicianAssets, isDealerSim, filters, page, pageSize]);

    const getReportParams = () => ({
        [currentTab.owner === 'Technician' ? 'technician_id' : 'dealer_id']: selectedOwner,
        search: filters.search || '',
        date_from: filters.date_from || '',
        date_to: filters.date_to || '',
        sim_type: isSim || isTechnicianAssets ? filters.simType || '' : '',
        sim_validity: isSim || isTechnicianAssets ? (filters.simValidity || '').replace(/\D/g, '') : '',
        sim_status: isDealerSim ? filters.status || '' : '',
        device_model: isSim ? '' : filters.deviceModel || '',
        asset: isTechnicianAssets ? filters.asset || '' : ''
    });

    const fetchAllReportRows = async () => {
        const isTechnician = currentTab.owner === 'Technician';
        const endpoint = isTechnicianAssets
            ? '/reports/technician_assets.php'
            : isTechnician
            ? currentTab.type === 'SIM' ? '/reports/sim_technician.php' : '/reports/device_technician.php'
            : currentTab.type === 'SIM' ? '/reports/sim_dealer.php' : '/reports/device_dealer.php';
        const rows = [];
        let pageNumber = 1;
        let totalPages = 1;
        do {
            const response = await api.get(endpoint, {
                params: {
                    ...getReportParams(),
                    page: pageNumber,
                    page_size: 100
                }
            });
            const data = response.data?.data || {};
            rows.push(...(data.report || []));
            totalPages = Number(data.pagination?.total_pages || 1);
            pageNumber += 1;
        } while (pageNumber <= totalPages);
        return rows;
    };

    const exportRows = (rows) => rows.map((row) => {
        if (isTechnicianAssets) {
            return {
                'Technician Name': row.technician_name,
                Asset: row.item_type,
                'Device Model': row.model_name || '-',
                'IMEI No': row.imei_no || '-',
                'SIM No': row.sim_no || '-',
                'SIM Type': row.sim_type || '-',
                'SIM Validity': row.sim_validity_months ? `${row.sim_validity_months} Months` : '-',
                'SIM Status': row.sim_status || '-',
                'Purchase Date': row.purchase_date,
                'Allocation Date': row.allocation_date,
                Notes: row.notes || '-'
            };
        }
        if (currentTab.type === 'SIM') {
            return {
                [`${currentTab.owner} Name`]: row[nameKey],
                'SIM No': row.sim_no,
                'SIM Type': row.sim_type || '-',
                'SIM Validity': row.sim_validity_months ? `${row.sim_validity_months} Months` : '-',
                'SIM Status': row.sim_status || '-',
                'SIM Purchase Date': row.sim_purchase_date,
                ...(isDealerSim ? {
                    'SIM Given Date': row.sim_given_date,
                    'SIM Activation Date': row.sim_activation_date,
                    'SIM Expiry Date': row.sim_expiry_date
                } : {}),
                'Allocation Date': row.allocation_date,
                Notes: row.notes || '-'
            };
        }
        return {
            [`${currentTab.owner} Name`]: row[nameKey],
            Model: row.model_name,
            'IMEI No': row.imei_no,
            'Device Purchase Date': row.device_purchase_date,
            'Allocation Date': row.allocation_date,
            Notes: row.notes || '-'
        };
    });

    const handleExportExcel = async () => {
        try {
            exportToExcel(exportRows(await fetchAllReportRows()), `${currentTab.owner}_${currentTab.type}_Report`);
        } catch (error) {
            console.error('Failed to export allocation report', error);
            setReportError(error.response?.data?.message || 'Failed to export allocation report.');
        }
    };
    const handleExportPDF = async () => {
        let rows;
        try {
            rows = await fetchAllReportRows();
        } catch (error) {
            console.error('Failed to export allocation report', error);
            setReportError(error.response?.data?.message || 'Failed to export allocation report.');
            return;
        }
        const columns = isTechnicianAssets
            ? [
                { header: 'Technician Name', key: 'technician_name' },
                { header: 'Asset', key: 'item_type' },
                { header: 'Device Model', key: 'model_name' },
                { header: 'IMEI No', key: 'imei_no' },
                { header: 'SIM No', key: 'sim_no' },
                { header: 'SIM Type', key: 'sim_type' },
                { header: 'SIM Validity', key: 'sim_validity_months' },
                { header: 'SIM Status', key: 'sim_status' },
                { header: 'Purchase Date', key: 'purchase_date' },
                { header: 'Allocation Date', key: 'allocation_date' },
                { header: 'Notes', key: 'notes' }
            ]
            : currentTab.type === 'SIM'
                ? [
                      { header: `${currentTab.owner} Name`, key: nameKey },
                      { header: 'SIM No', key: 'sim_no' },
                      { header: 'SIM Type', key: 'sim_type' },
                      { header: 'SIM Validity', key: 'sim_validity_months' },
                      { header: 'SIM Status', key: 'sim_status' },
                      { header: 'Purchase Date', key: 'sim_purchase_date' },
                      ...(isDealerSim ? [
                          { header: 'Given Date', key: 'sim_given_date' },
                          { header: 'Activation Date', key: 'sim_activation_date' },
                          { header: 'Expiry Date', key: 'sim_expiry_date' }
                      ] : []),
                      { header: 'Allocation Date', key: 'allocation_date' },
                      { header: 'Notes', key: 'notes' }
                  ]
                : [
                      { header: `${currentTab.owner} Name`, key: nameKey },
                      { header: 'Model', key: 'model_name' },
                      { header: 'IMEI No', key: 'imei_no' },
                      { header: 'Purchase Date', key: 'device_purchase_date' },
                      { header: 'Allocation Date', key: 'allocation_date' },
                      { header: 'Notes', key: 'notes' }
                  ];
        exportToPDF(rows, `${currentTab.owner}_${currentTab.type}_Report`, currentTab.label, columns);
    };

    const tableColSpan = isTechnicianAssets
        ? 11
        : currentTab.type === 'SIM'
            ? (isDealerSim ? 11 : 8)
            : 6;

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>Outward Reports</h2>
                    <p className="page-subtitle">Review dealer and technician stock allocations and export reports.</p>
                </div>
                <div className="header-actions">
                    {canExport && <button
                        className="btn btn-outline"
                        disabled={loading || totalItems === 0}
                        onClick={handleExportExcel}
                    >
                        <Download size={16} /> Export Excel
                    </button>}
                    {canExport && <button
                        className="btn btn-outline"
                        disabled={loading || totalItems === 0}
                        onClick={handleExportPDF}
                    >
                        <Download size={16} /> Export PDF
                    </button>}
                </div>
            </div>

            <div
                className="tabs-container"
                style={{
                    display: 'flex',
                    gap: '1rem',
                    marginBottom: '1.5rem',
                    borderBottom: '1px solid var(--border-color)',
                    flexWrap: 'wrap'
                }}
            >
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        className={`tab-btn ${activeTab === tab.key ? 'active' : ''}`}
                        onClick={() => {
                            setActiveTab(tab.key);
                            setSelectedOwner('');
                            setFilters(emptyTableFilters());
                            setPage(1);
                        }}
                    >
                        {tab.label}
                    </button>
                ))}
            </div>

            <div className="card" style={{ marginBottom: '1.5rem' }}>
                <div style={{ display: 'flex', gap: '1rem', flexWrap: 'wrap', alignItems: 'flex-end' }}>
                    <div className="form-group" style={{ maxWidth: '350px', margin: 0, flex: 1, minWidth: '240px' }}>
                        <label className="form-label">Filter by {currentTab.owner}</label>
                        <SearchableDropdown
                            options={[
                                { value: '', label: `All ${currentTab.owner}s` },
                                ...owners[ownerKey].map((owner) => ({ value: owner.id, label: owner[nameKey] }))
                            ]}
                            value={selectedOwner}
                            onChange={(value) => {
                                setSelectedOwner(value);
                                setPage(1);
                            }}
                            placeholder={`Search ${currentTab.owner}...`}
                        />
                    </div>
                </div>
                <div style={{ marginTop: '10px' }}>
                    <TableFilterBar
                        filters={filters}
                        onChange={(nextFilters) => {
                            setFilters(nextFilters);
                            setPage(1);
                        }}
                        onReset={() => {
                            setFilters(emptyTableFilters());
                            setSelectedOwner('');
                            setPage(1);
                        }}
                        items={reportData}
                        dateKeys={['allocation_date']}
                        deviceModelOptions={currentTab.type !== 'SIM' ? deviceModels : undefined}
                        simTypeOptions={isSim || isTechnicianAssets ? simTypes : undefined}
                        simValidityOptions={isSim || isTechnicianAssets ? simValidities : undefined}
                        showSimType={isSim || isTechnicianAssets}
                        showSimValidity={isSim || isTechnicianAssets}
                        statusOptions={isDealerSim ? simStatusOptions : undefined}
                        statusLabel="SIM Status"
                        statusPlaceholder="All SIM Statuses"
                        showStatus={isDealerSim}
                        showDeviceModel={currentTab.type !== 'SIM'}
                        showAsset={isTechnicianAssets}
                        searchPlaceholder="Search report results..."
                        gridCols={5}
                    />
                </div>
            </div>

            <div className="card">
                {reportError && <div className="alert alert-danger">{reportError}</div>}
                <div className="table-container">
                    <table>
                        <thead>
                            <tr>
                                <th>{currentTab.owner} Name</th>
                                {isTechnicianAssets ? (
                                    <>
                                        <th>Asset</th>
                                        <th>Device Model</th>
                                        <th>IMEI No</th>
                                        <th>SIM No</th>
                                        <th>SIM Type</th>
                                        <th>SIM Validity</th>
                                        <th>SIM Status</th>
                                        <th>Purchase Date</th>
                                    </>
                                ) : currentTab.type === 'SIM' ? (
                                    <>
                                        <th>SIM No</th>
                                        <th>SIM Type</th>
                                        <th>SIM Validity</th>
                                        <th>SIM Status</th>
                                        <th>SIM Purchase Date</th>
                                        {isDealerSim && <>
                                            <th>SIM Given Date</th>
                                            <th>SIM Activation Date</th>
                                            <th>SIM Expiry Date</th>
                                        </>}
                                    </>
                                ) : (
                                    <>
                                        <th>Model</th>
                                        <th>IMEI No</th>
                                        <th>Device Purchase Date</th>
                                    </>
                                )}
                                <th>Allocation Date</th>
                                <th>Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr>
                                    <td colSpan={tableColSpan} className="text-center">
                                        Loading report...
                                    </td>
                                </tr>
                            ) : reportData.length === 0 ? (
                                <tr>
                                    <td colSpan={tableColSpan} className="text-center empty-state">
                                        No records found for the selected filters.
                                    </td>
                                </tr>
                            ) : (
                                reportData.map((row, index) => (
                                    <tr key={index}>
                                        <td className="truncate-cell" title={row[nameKey]}>{row[nameKey]}</td>
                                        {isTechnicianAssets ? (
                                            <>
                                                <td>{row.item_type}</td>
                                                <td className="truncate-cell" title={row.model_name || ''}>{row.model_name || '-'}</td>
                                                <td className="truncate-cell" title={row.imei_no || ''}>{row.imei_no || '-'}</td>
                                                <td className="truncate-cell" title={row.sim_no || ''}>{row.sim_no || '-'}</td>
                                                <td>{row.sim_type || '-'}</td>
                                                <td>{row.sim_validity_months ? `${row.sim_validity_months} Months` : '-'}</td>
                                                <td>{row.sim_status || '-'}</td>
                                                <td>{formatDate(row.purchase_date)}</td>
                                            </>
                                        ) : currentTab.type === 'SIM' ? (
                                            <>
                                                <td className="truncate-cell" title={row.sim_no}>{row.sim_no}</td>
                                                <td>{row.sim_type || '-'}</td>
                                                <td>
                                                    {row.sim_validity_months
                                                        ? `${row.sim_validity_months} Months`
                                                        : '-'}
                                                </td>
                                                <td>{row.sim_status || '-'}</td>
                                                <td>{formatDate(row.sim_purchase_date)}</td>
                                                {isDealerSim && <>
                                                    <td>{formatDate(row.sim_given_date)}</td>
                                                    <td>{formatDate(row.sim_activation_date)}</td>
                                                    <td>{formatDate(row.sim_expiry_date)}</td>
                                                </>}
                                            </>
                                        ) : (
                                            <>
                                                <td className="truncate-cell" title={row.model_name}>{row.model_name}</td>
                                                <td className="truncate-cell" title={row.imei_no}>{row.imei_no}</td>
                                                <td>{formatDate(row.device_purchase_date)}</td>
                                            </>
                                        )}
                                        <td>{formatDate(row.allocation_date)}</td>
                                        <td className="truncate-cell" title={row.notes}>{row.notes || '-'}</td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination
                    currentPage={page}
                    totalItems={totalItems}
                    pageSize={pageSize}
                    onPageChange={setPage}
                    onPageSizeChange={(size) => {
                        setPageSize(size);
                    }}
                    itemName="allocated records"
                />
            </div>
        </div>
    );
};

export default DealerReports;
