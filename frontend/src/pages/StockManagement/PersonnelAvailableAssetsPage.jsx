import { useCallback, useEffect, useState } from 'react';
import { Search } from 'lucide-react';
import api from '../../services/api';
import Pagination from '../../components/Pagination/Pagination';
import { useAuth } from '../../context/AuthContext';
import { formatDate } from '../../utils/date';
import './PersonnelAvailableAssetsPage.css';

const PersonnelAvailableAssetsPage = ({ assetType }) => {
    const isDevice = assetType === 'device';
    const { user } = useAuth();
    const currentRole = String(user?.role?.name || user?.role || '').trim().toLowerCase();
    const showActivationDate = !isDevice && currentRole === 'dealer';
    const columnCount = isDevice ? 5 : (showActivationDate ? 6 : 5);
    const [assets, setAssets] = useState([]);
    const [search, setSearch] = useState('');
    const [appliedSearch, setAppliedSearch] = useState('');
    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(10);
    const [pagination, setPagination] = useState({ total: 0, page: 1, page_size: 10 });
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');

    const loadAssets = useCallback(async (targetPage, targetPageSize, targetSearch) => {
        try {
            setLoading(true);
            setError('');
            const response = await api.get('/stock/personnel_available.php', {
                params: {
                    asset: assetType,
                    page: targetPage,
                    page_size: targetPageSize,
                    search: targetSearch
                }
            });
            if (!response.data?.success) {
                throw new Error(response.data?.message || 'Unable to load available allocated stock.');
            }
            setAssets(response.data.data?.assets || []);
            const nextPagination = response.data.data?.pagination || {
                total: 0,
                page: targetPage,
                page_size: targetPageSize
            };
            setPagination(nextPagination);
            if (targetPage > nextPagination.total_pages) {
                setPage(nextPagination.total_pages);
            }
        } catch (loadError) {
            setError(loadError.response?.data?.message || loadError.message || 'Unable to load available allocated stock.');
            setAssets([]);
        } finally {
            setLoading(false);
        }
    }, [assetType]);

    useEffect(() => {
        loadAssets(page, pageSize, appliedSearch);
    }, [loadAssets, page, pageSize, appliedSearch]);

    const handleSearch = (event) => {
        event.preventDefault();
        setPage(1);
        setAppliedSearch(search.trim());
    };

    const updatePageSize = (nextPageSize) => {
        setPageSize(nextPageSize);
        setPage(1);
    };

    return (
        <div className="page-container">
            <div className="page-header">
                <div>
                    <h2>{isDevice ? 'Available Devices' : 'Available SIMs'}</h2>
                    <p className="page-subtitle">Stock allocated to your account and not yet used.</p>
                </div>
            </div>

            <div className="card">
                <form className="personnel-stock-search" onSubmit={handleSearch}>
                    <div className="search-input-wrapper">
                        <Search size={18} />
                        <input
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={isDevice ? 'Search IMEI or model...' : 'Search SIM number or type...'}
                            aria-label={isDevice ? 'Search available devices' : 'Search available SIMs'}
                        />
                    </div>
                    <button className="btn btn-primary" type="submit">Search</button>
                </form>

                {error && <div className="personnel-stock-error" role="alert">{error}</div>}

                <div className="table-container">
                    <table>
                        <thead>
                            {isDevice ? (
                                <tr>
                                    <th>Device Model</th>
                                    <th>IMEI No</th>
                                    <th>Allocation Date</th>
                                    <th>Purchase Date</th>
                                    <th>Software</th>
                                </tr>
                            ) : (
                                <tr>
                                    <th>SIM No</th>
                                    <th>SIM Type</th>
                                    <th>Validity</th>
                                    <th>Status</th>
                                    <th>Allocation Date</th>
                                    {showActivationDate && <th>Activation Date</th>}
                                </tr>
                            )}
                        </thead>
                        <tbody>
                            {loading ? (
                                <tr><td colSpan={columnCount} className="text-center">Loading stock...</td></tr>
                            ) : assets.length === 0 && !error ? (
                                <tr><td colSpan={columnCount} className="text-center empty-state">No available allocated stock found.</td></tr>
                            ) : assets.map((asset) => (
                                <tr key={asset.allocation_id}>
                                    {isDevice ? (
                                        <>
                                            <td>{asset.device_model || '-'}</td>
                                            <td>{asset.imei_no || '-'}</td>
                                            <td>{formatDate(asset.allocation_date)}</td>
                                            <td>{formatDate(asset.purchase_date)}</td>
                                            <td>{asset.software || '-'}</td>
                                        </>
                                    ) : (
                                        <>
                                            <td>{asset.sim_no || '-'}</td>
                                            <td>{asset.sim_type || '-'}</td>
                                            <td>{asset.validity_months ? `${asset.validity_months} Months` : '-'}</td>
                                            <td>{asset.sim_status || 'Available'}</td>
                                            <td>{formatDate(asset.allocation_date)}</td>
                                            {showActivationDate && <td>{formatDate(asset.activation_date)}</td>}
                                        </>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <Pagination
                    currentPage={pagination.page}
                    totalItems={pagination.total}
                    pageSize={pagination.page_size}
                    onPageChange={setPage}
                    onPageSizeChange={updatePageSize}
                    itemName={isDevice ? 'devices' : 'SIMs'}
                />
            </div>
        </div>
    );
};

export default PersonnelAvailableAssetsPage;
