import { useRef, useState } from 'react';
import { CalendarDays } from 'lucide-react';
import { formatDate, getTodayDate, isFutureDate, parseDate } from '../utils/date';

const DateInput = ({ value, onChange, onBlur, name, allowFuture = false, min, max, ...props }) => {
    const sourceValue = value instanceof Date ? value.getTime() : String(value ?? '');
    const [draft, setDraft] = useState(() => ({
        sourceValue,
        text: value ? formatDate(value) : ''
    }));
    const text = draft.sourceValue === sourceValue ? draft.text : value ? formatDate(value) : '';
    const [error, setError] = useState('');
    const dateInputRef = useRef(null);
    const isoValue = parseDate(value) || '';
    const minDate = min ? parseDate(min) : '';
    const maxDate = max ? parseDate(max) : (allowFuture ? '' : getTodayDate());
    const isDisabled = Boolean(props.disabled || props.readOnly);

    const updateText = (nextText, nextSourceValue = sourceValue) => {
        setDraft({ sourceValue: nextSourceValue, text: nextText });
    };

    const commitDate = (nextValue) => {
        if (!nextValue) {
            setError('');
            updateText('');
            onChange('');
            return true;
        }
        const parsed = parseDate(nextValue);
        if (!parsed) return false;
        if (minDate && parsed < minDate) {
            setError(`Date must be on or after ${formatDate(minDate)}.`);
            return false;
        }
        if (maxDate && parsed > maxDate) {
            setError(`Date must be on or before ${formatDate(maxDate)}.`);
            return false;
        }
        if (!allowFuture && isFutureDate(parsed)) {
            setError('Future dates are not allowed.');
            return false;
        }
        setError('');
        updateText(formatDate(parsed), parsed);
        onChange(parsed);
        return true;
    };

    return (
        <>
            <div className="date-input-control" style={{ display: 'flex', alignItems: 'center', gap: 4 }}>
                <input
                    {...props}
                    type="text"
                    style={{ ...props.style, flex: '1 1 auto', minWidth: 0 }}
                    inputMode="numeric"
                    value={text}
                    placeholder="dd-mm-yyyy"
                    aria-invalid={Boolean(error)}
                    onBlur={(event) => {
                        if (!text) {
                            if (value) onChange('');
                            updateText('');
                            setError('');
                        } else {
                            const parsedText = parseDate(text);
                            if (!parsedText) {
                                setError('Enter a valid date in DD-MM-YYYY format.');
                            } else if (parsedText !== parseDate(value) && !commitDate(parsedText)) {
                                setError('Enter a valid date in DD-MM-YYYY format.');
                            }
                        }
                        onBlur?.(event);
                    }}
                    onChange={(event) => {
                        const nextText = event.target.value;
                        updateText(nextText);
                        setError('');
                        if (parseDate(nextText)) commitDate(nextText);
                    }}
                />
                <span style={{ position: 'relative', display: 'inline-flex', flex: '0 0 auto' }}>
                    <button
                        type="button"
                        className="btn btn-outline"
                        aria-label="Choose date"
                        disabled={isDisabled}
                        onClick={() => {
                            const picker = dateInputRef.current;
                            if (typeof picker?.showPicker === 'function') picker.showPicker();
                            else picker?.click();
                        }}
                        style={{ padding: '0.45rem' }}
                    >
                        <CalendarDays size={16} />
                    </button>
                    <input
                        ref={dateInputRef}
                        type="date"
                        name={name}
                        value={isoValue}
                        min={minDate || undefined}
                        max={maxDate || undefined}
                        disabled={props.disabled}
                        aria-hidden="true"
                        tabIndex={-1}
                        onChange={(event) => commitDate(event.target.value)}
                        style={{ position: 'absolute', inset: 0, width: '100%', height: '100%', opacity: 0, pointerEvents: 'none' }}
                    />
                </span>
            </div>
            {error && <div className="text-danger">{error}</div>}
        </>
    );
};

export default DateInput;
