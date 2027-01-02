export function formatBytes(bytes) {
    if (!Number.isFinite(bytes) || bytes < 0) {
        throw new RangeError('Byte count must be a non-negative finite number.');
    }

    if (bytes < 1024) {
        return `${bytes} B`;
    }

    const units = ['KB', 'MB', 'GB'];
    let value = bytes / 1024;
    let unitIndex = 0;

    while (value >= 1024 && unitIndex < units.length - 1) {
        value /= 1024;
        unitIndex += 1;
    }

    const formatted = value >= 10 ? value.toFixed(1) : value.toFixed(2);
    return `${formatted} ${units[unitIndex]}`;
}

export function formatDimensions(widthPt, heightPt) {
    const ptToMm = 25.4 / 72;
    const widthMm = Math.round(widthPt * ptToMm);
    const heightMm = Math.round(heightPt * ptToMm);

    return `${widthMm} × ${heightMm} mm (${Math.round(widthPt)} × ${Math.round(heightPt)} pt)`;
}

export function formatDateTime(isoString) {
    if (!isoString) {
        return '—';
    }

    const date = new Date(isoString);
    if (Number.isNaN(date.getTime())) {
        return isoString;
    }

    return new Intl.DateTimeFormat(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(date);
}
