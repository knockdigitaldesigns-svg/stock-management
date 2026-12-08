import { useState, useRef, useEffect } from 'react';
import { createPortal } from 'react-dom';
import './SearchableDropdown.css';
import useDropdownMenuPosition from '../../hooks/useDropdownMenuPosition';

const SearchableDropdown = ({
    options,
    value,
    onChange,
    placeholder = "Select an option...",
    disabled = false,
    'aria-label': ariaLabel,
    menuClassName = '',
    onSearchChange,
    loading = false
}) => {
    const safeOptions = Array.isArray(options) ? options : [];
    const [isOpen, setIsOpen] = useState(false);
    const [searchTerm, setSearchTerm] = useState("");
    const [highlightedIndex, setHighlightedIndex] = useState(-1);
    const dropdownRef = useRef(null);
    const listRef = useRef(null);
    const { menuRef, menuStyle } = useDropdownMenuPosition(isOpen, dropdownRef, () => setIsOpen(false));

    useEffect(() => {
        const handleClickOutside = (event) => {
            if (
                dropdownRef.current &&
                !dropdownRef.current.contains(event.target) &&
                !(event.target instanceof Element && event.target.closest('.dropdown-menu'))
            ) {
                setIsOpen(false);
            }
        };

        document.addEventListener("mousedown", handleClickOutside);
        return () => document.removeEventListener("mousedown", handleClickOutside);
    }, []);

    const filteredOptions = safeOptions.filter(option =>
        String(option?.label ?? '').toLowerCase().includes(searchTerm.toLowerCase())
    );

    const selectedOption = safeOptions.find(opt => String(opt.value) === String(value));

    const handleSelect = (val) => {
        onChange(val);
        setIsOpen(false);
        setSearchTerm("");
    };

    const openDropdown = () => {
        if (onSearchChange) {
            setSearchTerm("");
            setHighlightedIndex(-1);
            onSearchChange('');
        }
        setIsOpen(true);
    };

    const handleToggle = () => {
        if (disabled) return;
        if (isOpen) setIsOpen(false);
        else openDropdown();
    };

    const handleKeyDown = (e) => {
        if (!isOpen) return;

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setHighlightedIndex(prev => Math.min(prev + 1, filteredOptions.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setHighlightedIndex(prev => Math.max(prev - 1, 0));
        } else if (e.key === 'Enter' && highlightedIndex >= 0 && highlightedIndex < filteredOptions.length) {
            e.preventDefault();
            handleSelect(filteredOptions[highlightedIndex].value);
        } else if (e.key === 'Escape') {
            setIsOpen(false);
        }
    };

    useEffect(() => {
        if (highlightedIndex >= 0 && listRef.current) {
            const items = listRef.current.querySelectorAll('.dropdown-item:not(.no-results)');
            if (items[highlightedIndex]) {
                items[highlightedIndex].scrollIntoView({ block: 'nearest' });
            }
        }
    }, [highlightedIndex]);

    return (
        <div className="searchable-dropdown" ref={dropdownRef}>
            <div 
                className={`dropdown-header ${isOpen ? 'open' : ''} ${disabled ? 'disabled' : ''}`} 
                onClick={handleToggle}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' || event.key === ' ' || event.key === 'ArrowDown') {
                        event.preventDefault();
                        openDropdown();
                    }
                }}
                role="combobox"
                aria-haspopup="listbox"
                aria-label={ariaLabel}
                aria-expanded={isOpen}
                aria-disabled={disabled}
                tabIndex={disabled ? -1 : 0}
            >
                <span className={selectedOption ? 'selected-text' : 'placeholder-text'} title={selectedOption ? selectedOption.label : ''}>
                    {selectedOption ? selectedOption.label : placeholder}
                </span>
                <span className="arrow">{isOpen ? '▲' : '▼'}</span>
            </div>

            {isOpen && createPortal(
                <div ref={menuRef} className={`dropdown-menu ${menuClassName}`.trim()} style={menuStyle}>
                    <input 
                        type="text"
                        className="dropdown-search-input"
                        placeholder="Search..."
                        value={searchTerm}
                        onChange={(e) => {
                            setSearchTerm(e.target.value);
                            setHighlightedIndex(-1);
                            onSearchChange?.(e.target.value);
                        }}
                        onKeyDown={handleKeyDown}
                        autoFocus
                    />
                    <ul className="dropdown-list" role="listbox" ref={listRef}>
                        {loading ? (
                            <li className="dropdown-item no-results">Loading options...</li>
                        ) : filteredOptions.length > 0 ? (
                            filteredOptions.map((option, index) => (
                                <li 
                                    key={String(option.value)} 
                                    className={`dropdown-item ${String(option.value) === String(value) ? 'selected' : ''} ${index === highlightedIndex ? 'highlighted' : ''}`}
                                    onClick={() => handleSelect(option.value)}
                                    title={option.label}
                                    role="option"
                                    aria-selected={String(option.value) === String(value)}
                                >
                                    {option.label}
                                </li>
                            ))
                        ) : (
                            <li className="dropdown-item no-results">No options found</li>
                        )}
                    </ul>
                </div>,
                document.body
            )}
        </div>
    );
};

export default SearchableDropdown;
