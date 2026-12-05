import { useLayoutEffect, useRef, useState } from 'react';

const MAX_MENU_HEIGHT = 250;
const MIN_BELOW_HEIGHT = 120;
const MENU_GAP = 4;

const getBoundaryRect = (anchor) => {
    const boundary = anchor.closest('.modal-body, .modal-shell, .modal-content');
    if (boundary) return boundary.getBoundingClientRect();
    return {
        top: 0,
        right: window.innerWidth,
        bottom: window.innerHeight,
        left: 0
    };
};

const useDropdownMenuPosition = (isOpen, anchorRef, onAnchorHidden) => {
    const menuRef = useRef(null);
    const onAnchorHiddenRef = useRef(onAnchorHidden);
    const [menuStyle, setMenuStyle] = useState({ top: 0, left: 0, width: 0, maxHeight: MAX_MENU_HEIGHT });

    useLayoutEffect(() => {
        onAnchorHiddenRef.current = onAnchorHidden;
    }, [onAnchorHidden]);

    useLayoutEffect(() => {
        if (!isOpen) return undefined;

        const updatePosition = () => {
            const anchor = anchorRef.current;
            if (!anchor) return;

            const rect = anchor.getBoundingClientRect();
            const bounds = getBoundaryRect(anchor);
            const topBoundary = Math.max(0, bounds.top);
            const bottomBoundary = Math.min(window.innerHeight, bounds.bottom);
            const leftBoundary = Math.max(0, bounds.left);
            const rightBoundary = Math.min(window.innerWidth, bounds.right);

            if (rect.bottom <= topBoundary || rect.top >= bottomBoundary || rect.right <= leftBoundary || rect.left >= rightBoundary) {
                onAnchorHiddenRef.current?.();
                return;
            }

            const roomAbove = Math.max(0, rect.top - topBoundary - MENU_GAP);
            const roomBelow = Math.max(0, bottomBoundary - rect.bottom - MENU_GAP);
            const openBelow = roomBelow >= MIN_BELOW_HEIGHT || roomBelow >= roomAbove;
            const maxHeight = Math.min(MAX_MENU_HEIGHT, openBelow ? roomBelow : roomAbove);
            const width = Math.min(Math.max(rect.width, 220), Math.max(0, rightBoundary - leftBoundary));
            const left = Math.max(leftBoundary, Math.min(rect.left, rightBoundary - width));
            const top = openBelow
                ? rect.bottom + MENU_GAP
                : rect.top - maxHeight - MENU_GAP;

            setMenuStyle({ top, left, width, maxHeight });
        };

        updatePosition();
        window.addEventListener('resize', updatePosition);
        window.addEventListener('scroll', updatePosition, true);
        return () => {
            window.removeEventListener('resize', updatePosition);
            window.removeEventListener('scroll', updatePosition, true);
        };
    }, [anchorRef, isOpen]);

    return { menuRef, menuStyle };
};

export default useDropdownMenuPosition;
