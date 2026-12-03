export const HARDWARE_DATA_ROW_SELECTOR = 'tr[data-hardware-order]';

const isEmptyStateRow = (row) => row.hasAttribute('data-hardware-empty-state')
    || row.querySelector('td.dashboard-cases-empty') !== null;

export const visibleHardwareDataRowCount = (tbody) => {
    if (!tbody) {
        return 0;
    }

    return Array.from(tbody.querySelectorAll(HARDWARE_DATA_ROW_SELECTOR)).filter((row) => {
        return !row.hidden && !row.classList.contains('d-none');
    }).length;
};

/**
 * Show the queue empty state only when the active tbody has zero rendered data rows.
 * Removes an empty-state row that was appended under or beside existing rows.
 */
export const syncHardwareQueueEmptyState = (tbody) => {
    if (!tbody) {
        return 0;
    }

    const count = visibleHardwareDataRowCount(tbody);
    const emptyRows = Array.from(tbody.querySelectorAll('tr')).filter(isEmptyStateRow);

    if (count > 0) {
        emptyRows.forEach((row) => row.remove());

        return count;
    }

    emptyRows.slice(1).forEach((row) => row.remove());

    return count;
};
