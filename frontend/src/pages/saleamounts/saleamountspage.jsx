import { useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Plus, Eye, Edit, Trash2, Search, RotateCcw, ChevronDown } from 'lucide-react';

import api from '../../services/api';
import Modal from '../../components/Modal/Modal';
import Pagination from '../../components/Pagination/Pagination';
import usePagination from '../../hooks/usePagination';
import RecordViewModal from '../../components/RecordViewModal/RecordViewModal';
import { useAuth } from '../../context/AuthContext';
import { showGlobalError } from '../../context/ErrorContext';
import { formatDate } from '../../utils/date';
import { fetchAllPaginatedRecords } from '../../utils/fetchAllPaginatedRecords';
import useDropdownMenuPosition from '../../hooks/useDropdownMenuPosition';
import './saleamountspage.css';

const DeviceTypeMultiSelect = ({ deviceTypes, value, onChange }) => {
    const [isOpen, setIsOpen] = useState(false);
    const [searchTerm, setSearchTerm] = useState('');
    const dropdownRef = useRef(null);
    const { menuRef, menuStyle } = useDropdownMenuPosition(isOpen, dropdownRef, () => setIsOpen(false));
    const selectedIds = new Set(value.map(String));
    const selectedNames = deviceTypes
        .filter((type) => selectedIds.has(String(type.id)))
        .map((type) => type.device_type);
    const filteredTypes = deviceTypes.filter((type) =>
        type.device_type.toLowerCase().includes(searchTerm.trim().toLowerCase())
    );

    useEffect(() => {
        const closeOnOutsideClick = (event) => {
            const clickedMenu = event.target instanceof Element &&
                event.target.closest('.sale-device-type-dropdown-menu');
            if (!dropdownRef.current?.contains(event.target) && !clickedMenu) {
                setIsOpen(false);
            }
        };
        document.addEventListener('mousedown', closeOnOutsideClick);
        return () => document.removeEventListener('mousedown', closeOnOutsideClick);
    }, []);

    const toggleDeviceType = (deviceTypeId) => {
        const id = String(deviceTypeId);
        onChange(selectedIds.has(id)
            ? value.filter((selectedId) => String(selectedId) !== id)
            : [...value, id]);
    };

    return (
        <div className="sale-device-type-dropdown" ref={dropdownRef}>
            <button
                type="button"
                className="form-control sale-device-type-dropdown-trigger"
                onClick={() => setIsOpen((open) => !open)}
                aria-label="Device types for Lead Converter"
                aria-haspopup="listbox"
                aria-expanded={isOpen}
                disabled={deviceTypes.length === 0}
            >
                <span title={selectedNames.join(', ')}>
                    {selectedNames.length ? selectedNames.join(', ') : 'Select device types'}
                </span>
                <ChevronDown size={16} aria-hidden="true" />
            </button>
            {isOpen && createPortal(
                <div
                    className="sale-device-type-dropdown-menu"
                    ref={menuRef}
                    style={menuStyle}
                    role="listbox"
                    aria-label="Available device types"
                    aria-multiselectable="true"
                >
                    <input
                        type="search"
                        className="sale-device-type-dropdown-search"
                        placeholder="Search device types..."
                        value={searchTerm}
                        onChange={(event) => setSearchTerm(event.target.value)}
                        aria-label="Search device types"
                    />
                    <div className="sale-device-type-dropdown-options">
                        {filteredTypes.length ? filteredTypes.map((type) => (
                            <label className="sale-device-type-dropdown-option" key={type.id}>
                                <input
                                    type="checkbox"
                                    checked={selectedIds.has(String(type.id))}
                                    onChange={() => toggleDeviceType(type.id)}
                                />
                                <span>{type.device_type}</span>
                            </label>
                        )) : (
                            <div className="sale-device-type-dropdown-empty">No device types found.</div>
                        )}
                    </div>
                </div>,
                document.body
            )}
        </div>
    );
};

const SaleAmountsPage = () => {
    const { hasPermission } = useAuth();

    // =========================================================
    // STATE
    // =========================================================

    const [saleAmounts, setSaleAmounts] = useState([]);
    const [deviceTypes, setDeviceTypes] = useState([]);
    const [loading, setLoading] = useState(false);

    // Filters
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState('');

    // Modal
    const [showModal, setShowModal] = useState(false);
    const [editingSaleAmount, setEditingSaleAmount] =
        useState(null);

    // Form
    const [saleAmount, setSaleAmount] = useState('');
    const [deviceTypeIds, setDeviceTypeIds] = useState([]);
    const [status, setStatus] = useState('Active');

    // View / Delete
    const [viewingSaleAmount, setViewingSaleAmount] =
        useState(null);

    const [deleteTarget, setDeleteTarget] =
        useState(null);

    // Messages
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');
    const [saving, setSaving] = useState(false);

    const triggerError = (msg) => {
        setError(msg);
        showGlobalError(msg);
    };

    // =========================================================
    // FETCH
    // =========================================================

    const fetchSaleAmounts = async () => {
        setLoading(true);
        setError('');

        try {
            const [amounts, deviceTypeResponse] = await Promise.all([
                fetchAllPaginatedRecords('/sale_amounts/list.php', 'sale_amounts'),
                api.get('/sale_amounts/device_types.php')
            ]);
            if (!deviceTypeResponse.data?.success) {
                throw new Error(deviceTypeResponse.data?.message || 'Unable to load device types for sale pricing.');
            }
            setSaleAmounts(amounts);
            setDeviceTypes(deviceTypeResponse.data.data?.device_types || []);
        } catch (err) {
            triggerError(
                err.response?.data?.message ||
                err.message ||
                'Unable to load sale amounts.'
            );
        } finally {
            setLoading(false);
        }
    };

    useEffect(() => {
        fetchSaleAmounts();
    }, []);

    // =========================================================
    // FILTER
    // =========================================================

    const filteredSaleAmounts = useMemo(() => {
        const searchValue =
            search.trim().toLowerCase();

        return saleAmounts.filter((item) => {
            const amount =
                String(item.sale_amount ?? '');

            const matchesSearch =
                !searchValue ||
                amount.includes(searchValue);

            const matchesStatus =
                !statusFilter ||
                item.status === statusFilter;

            return (
                matchesSearch &&
                matchesStatus
            );
        });
    }, [
        saleAmounts,
        search,
        statusFilter
    ]);

    // =========================================================
    // PAGINATION
    // =========================================================

    const {
        page,
        setPage,
        pageSize,
        setPageSize,
        totalItems,
        paginatedItems,
    } = usePagination(
        filteredSaleAmounts,
        10,
        [search, statusFilter]
    );

    // =========================================================
    // RESET FORM
    // =========================================================

    const resetForm = () => {
        setSaleAmount('');
        setDeviceTypeIds([]);
        setStatus('Active');
        setEditingSaleAmount(null);
    };

    // =========================================================
    // OPEN ADD
    // =========================================================

    const openAddModal = () => {
        resetForm();

        setError('');
        setMessage('');

        setShowModal(true);
    };

    // =========================================================
    // OPEN EDIT
    // =========================================================

    const openEditModal = (item) => {
        setEditingSaleAmount(item);

        setSaleAmount(
            item.sale_amount !== undefined &&
            item.sale_amount !== null
                ? String(item.sale_amount)
                : ''
        );
        setDeviceTypeIds((item.device_type_ids || []).map((id) => String(id)));

        setStatus(
            item.status || 'Active'
        );

        setError('');
        setMessage('');

        setShowModal(true);
    };

    // =========================================================
    // CLOSE MODAL
    // =========================================================

    const closeModal = () => {
        if (saving) return;

        setShowModal(false);
        resetForm();
        setError('');
    };

    // =========================================================
    // SAVE / UPDATE
    // =========================================================

    const handleSave = async (event) => {
        event.preventDefault();

        setError('');
        setMessage('');

        const amount =
            saleAmount.trim();

        if (!amount) {
            triggerError(
                'Sale amount is required.'
            );
            return;
        }

        if (!/^\d+(\.\d{1,2})?$/.test(amount)) {
            triggerError(
                'Enter a valid sale amount.'
            );
            return;
        }

        const numericAmount =
            Number(amount);

        if (
            !Number.isFinite(numericAmount) ||
            numericAmount <= 0
        ) {
            triggerError(
                'Sale amount must be greater than 0.'
            );
            return;
        }

        if (
            !['Active', 'Inactive'].includes(
                status
            )
        ) {
            triggerError(
                'Invalid status.'
            );
            return;
        }

        setSaving(true);

        try {
            const payload = {
                sale_amount:
                    numericAmount,
                device_type_ids: deviceTypeIds.map(Number),
                status,
            };

            let response;

            if (editingSaleAmount) {
                response = await api.post(
                    '/sale_amounts/update.php',
                    {
                        id:
                            editingSaleAmount.id,
                        ...payload,
                    }
                );
            } else {
                response = await api.post(
                    '/sale_amounts/create.php',
                    payload
                );
            }

            if (response.data?.success) {
                setShowModal(false);
                resetForm();

                setMessage(
                    response.data?.message ||
                    (
                        editingSaleAmount
                            ? 'Sale amount updated successfully.'
                            : 'Sale amount added successfully.'
                    )
                );

                await fetchSaleAmounts();

                setPage(1);
            } else {
                triggerError(
                    response.data?.message ||
                    'Unable to save sale amount.'
                );
            }
        } catch (err) {
            triggerError(
                err.response?.data?.message ||
                'Unable to save sale amount.'
            );
        } finally {
            setSaving(false);
        }
    };

    // =========================================================
    // DELETE
    // =========================================================

    const handleDelete = async () => {
        if (!deleteTarget) return;

        setError('');

        try {
            const response = await api.post(
                '/sale_amounts/delete.php',
                {
                    id: deleteTarget.id,
                }
            );

            if (response.data?.success) {
                setDeleteTarget(null);

                setMessage(
                    response.data?.message ||
                    'Sale amount deleted successfully.'
                );

                await fetchSaleAmounts();

                setPage(1);
            } else {
                triggerError(
                    response.data?.message ||
                    'Unable to delete sale amount.'
                );
            }
        } catch (err) {
            triggerError(
                err.response?.data?.message ||
                'Unable to delete sale amount.'
            );
        }
    };

    // =========================================================
    // RESET FILTERS
    // =========================================================

    const resetFilters = () => {
        setSearch('');
        setStatusFilter('');
        setPage(1);
    };

    // =========================================================
    // FORMAT AMOUNT
    // =========================================================

    const formatAmount = (amount) => {
        const numericAmount =
            Number(amount);

        if (!Number.isFinite(numericAmount)) {
            return amount;
        }

        return `₹${numericAmount.toLocaleString(
            'en-IN',
            {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            }
        )}`;
    };

    // =========================================================
    // RENDER
    // =========================================================

    return (
        <div className="page-container">

            {/* =================================================
                HEADER
            ================================================= */}

            <div className="page-header">

                <div>
                    <h2>Sale Amount</h2>

                    <p className="page-subtitle">
                        Manage sale amount options for customer payments and map preset prices to device types for Lead Converter.
                    </p>
                </div>

                <div className="header-actions">

                    {hasPermission(
                        'sale_amounts.add'
                    ) && (
                        <button
                            type="button"
                            className="btn btn-primary"
                            onClick={
                                openAddModal
                            }
                        >
                            <Plus size={16} />
                            Add Sale Amount
                        </button>
                    )}

                </div>

            </div>

            {/* =================================================
                SUCCESS MESSAGE
            ================================================= */}

            {message && (
                <div className="alert alert-success">
                    {message}
                </div>
            )}

            {/* =================================================
                ERROR MESSAGE
            ================================================= */}

            {error && !showModal && (
                <div className="alert alert-danger">
                    {error}
                </div>
            )}

            {/* =================================================
                FILTER + TABLE CARD
            ================================================= */}

            <div className="card">

                {/* FILTERS */}
                <div className="table-filter-card card" style={{ padding: '20px 22px', marginBottom: '20px' }}>
                    <div className="table-filter-grid">

                        {/* SEARCH */}
                        <div className="filter-group">
                            <label className="filter-label">Search</label>
                            <div className="search-input-wrapper">
                                <Search size={16} className="search-icon" />
                                <input
                                    type="text"
                                    placeholder="Search Sale Amount"
                                    value={search}
                                    onChange={(event) => {
                                        setSearch(event.target.value);
                                        setPage(1);
                                    }}
                                    className="form-control filter-input has-icon table-filter-search"
                                />
                            </div>
                        </div>

                        {/* STATUS */}
                        <div className="filter-group">
                            <label className="filter-label">Status</label>
                            <select
                                value={statusFilter}
                                onChange={(event) => {
                                    setStatusFilter(event.target.value);
                                    setPage(1);
                                }}
                                className="form-control filter-input"
                            >
                                <option value="">All Statuses</option>
                                <option value="Active">Active</option>
                                <option value="Inactive">Inactive</option>
                            </select>
                        </div>

                    </div>
                    
                    {/* RESET & SEARCH */}
                    <div className="table-filter-actions">
                        <button type="button" className="btn btn-primary table-filter-btn" onClick={() => setPage(1)}>
                            <Search size={16} /> Search
                        </button>
                        <button
                            type="button"
                            className="btn btn-secondary table-filter-btn"
                            onClick={resetFilters}
                        >
                            <RotateCcw size={16} /> Reset
                        </button>
                    </div>
                </div>

                {/* =================================================
                    TABLE
                ================================================= */}

                <div className="table-container">

                    <table>

                        <thead>

                            <tr>

                                <th>
                                    Sale Amount
                                </th>

                                <th>
                                    Device Types
                                </th>

                                <th>
                                    Status
                                </th>

                                <th>
                                    Created Date
                                </th>

                                <th>
                                    Actions
                                </th>

                            </tr>

                        </thead>

                        <tbody>

                            {loading ? (

                                <tr>

                                    <td
                                        colSpan="5"
                                        className="text-center"
                                    >
                                        Loading sale amounts...
                                    </td>

                                </tr>

                            ) : paginatedItems.length === 0 ? (

                                <tr>

                                    <td
                                        colSpan="5"
                                        className="text-center empty-state"
                                    >
                                        No sale amount
                                        records found.
                                    </td>

                                </tr>

                            ) : (

                                paginatedItems.map(
                                    (item) => (

                                        <tr
                                            key={
                                                item.id
                                            }
                                        >

                                            <td
                                                style={{
                                                    fontWeight:
                                                        500,
                                                }}
                                            >
                                                {
                                                    formatAmount(
                                                        item.sale_amount
                                                    )
                                                }
                                            </td>

                                            <td>
                                                {(item.device_type_ids || [])
                                                    .map((id) => deviceTypes.find((type) => Number(type.id) === Number(id))?.device_type)
                                                    .filter(Boolean)
                                                    .join(', ') || 'Not mapped'}
                                            </td>

                                            <td>

                                                <span
                                                    className={`badge ${item.status === 'Active' ? 'badge-success' : 'badge-danger'}`}
                                                >
                                                    {
                                                        item.status
                                                    }
                                                </span>

                                            </td>

                                            <td>
                                                {formatDate(item.created_at)}
                                            </td>

                                            <td>

                                                <div className="action-buttons">

                                                    {/* VIEW */}

                                                    <button
                                                        type="button"
                                                        className="icon-btn view"
                                                        title="View"
                                                        onClick={() =>
                                                            setViewingSaleAmount(
                                                                item
                                                            )
                                                        }
                                                    >
                                                        <Eye
                                                            size={
                                                                16
                                                            }
                                                        />
                                                    </button>

                                                    {/* EDIT */}

                                                    {hasPermission(
                                                        'sale_amounts.edit'
                                                    ) && (
                                                        <button
                                                            type="button"
                                                            className="icon-btn edit"
                                                            title="Edit"
                                                            onClick={() =>
                                                                openEditModal(
                                                                    item
                                                                )
                                                            }
                                                        >
                                                            <Edit
                                                                size={
                                                                    16
                                                                }
                                                            />
                                                        </button>
                                                    )}

                                                    {/* DELETE */}

                                                    {hasPermission(
                                                        'sale_amounts.delete'
                                                    ) && (
                                                        <button
                                                            type="button"
                                                            className="icon-btn delete"
                                                            title="Delete"
                                                            onClick={() =>
                                                                setDeleteTarget(
                                                                    item
                                                                )
                                                            }
                                                        >
                                                            <Trash2
                                                                size={
                                                                    16
                                                                }
                                                            />
                                                        </button>
                                                    )}

                                                </div>

                                            </td>

                                        </tr>

                                    )
                                )

                            )}

                        </tbody>

                    </table>

                </div>

                {/* =================================================
                    PAGINATION
                ================================================= */}

                <Pagination
                    currentPage={page}
                    totalItems={totalItems}
                    pageSize={pageSize}
                    onPageChange={setPage}
                    onPageSizeChange={
                        setPageSize
                    }
                    itemName="sale amounts"
                />

            </div>

            {/* =====================================================
                ADD / EDIT MODAL
            ===================================================== */}

            {showModal && (

                <Modal
                    isOpen
                    title={
                        editingSaleAmount
                            ? 'Edit Sale Amount'
                            : 'Add Sale Amount'
                    }
                    onClose={
                        closeModal
                    }
                    maxWidth="480px"
                    footer={
                        <>
                            <button
                                type="button"
                                className="btn btn-outline"
                                onClick={
                                    closeModal
                                }
                                disabled={
                                    saving
                                }
                            >
                                Cancel
                            </button>

                            <button
                                type="submit"
                                form="saleAmountForm"
                                className="btn btn-primary"
                                disabled={
                                    saving
                                }
                            >
                                {saving
                                    ? 'Saving...'
                                    : editingSaleAmount
                                        ? 'Update Sale Amount'
                                        : 'Save Sale Amount'}
                            </button>
                        </>
                    }
                >

                    <form
                        id="saleAmountForm"
                        onSubmit={
                            handleSave
                        }
                    >

                        {/* MODAL ERROR */}

                        {error && (
                            <div className="alert alert-danger">
                                {error}
                            </div>
                        )}

                        {/* SALE AMOUNT */}

                        <div className="form-group">

                            <label className="form-label">

                                Sale Amount

                                <span className="required">
                                    *
                                </span>

                            </label>

                            <input
                                type="number"
                                className="form-control"
                                value={
                                    saleAmount
                                }
                                onChange={(event) =>
                                    setSaleAmount(
                                        event.target.value
                                    )
                                }
                                placeholder="Enter sale amount"
                                min="0.01"
                                step="0.01"
                                required
                                autoFocus
                            />

                        </div>

                        <div className="form-group">
                            <label className="form-label">
                                Device Types for Lead Converter
                            </label>
                            <DeviceTypeMultiSelect
                                deviceTypes={deviceTypes}
                                value={deviceTypeIds}
                                onChange={setDeviceTypeIds}
                            />
                            <small>Select every device type that can use this preset price.</small>
                        </div>

                        {/* STATUS */}

                        <div className="form-group">

                            <label className="form-label">

                                Status

                                <span className="required">
                                    *
                                </span>

                            </label>

                            <select
                                className="form-control"
                                value={
                                    status
                                }
                                onChange={(event) =>
                                    setStatus(
                                        event.target.value
                                    )
                                }
                                required
                            >

                                <option value="Active">
                                    Active
                                </option>

                                <option value="Inactive">
                                    Inactive
                                </option>

                            </select>

                        </div>

                    </form>

                </Modal>

            )}

            {/* =====================================================
                DELETE MODAL
            ===================================================== */}

            {deleteTarget && (

                <Modal
                    isOpen
                    title="Delete Sale Amount"
                    onClose={() =>
                        setDeleteTarget(
                            null
                        )
                    }
                    maxWidth="420px"
                    footer={
                        <>
                            <button
                                type="button"
                                className="btn btn-outline"
                                onClick={() =>
                                    setDeleteTarget(
                                        null
                                    )
                                }
                            >
                                Cancel
                            </button>

                            <button
                                type="button"
                                className="btn btn-danger"
                                onClick={
                                    handleDelete
                                }
                            >
                                Delete
                            </button>
                        </>
                    }
                >

                    <p>

                        Are you sure you want
                        to delete

                        <strong>
                            {' '}
                            {
                                formatAmount(
                                    deleteTarget.sale_amount
                                )
                            }
                        </strong>
                        ?

                    </p>

                </Modal>

            )}

            {/* =====================================================
                VIEW MODAL
            ===================================================== */}

            {viewingSaleAmount && (

                <RecordViewModal
                    isOpen={
                        !!viewingSaleAmount
                    }
                    onClose={() =>
                        setViewingSaleAmount(
                            null
                        )
                    }
                    title="Sale Amount Details"
                    record={
                        viewingSaleAmount
                    }
                    fields={[
                        {
                            label:
                                'Sale Amount',
                            key:
                                'sale_amount',
                            render: (value) =>
                                formatAmount(
                                    value
                                ),
                        },
                        {
                            label:
                                'Status',
                            key:
                                'status',
                        },
                    ]}
                />

            )}

        </div>
    );
};

export default SaleAmountsPage;