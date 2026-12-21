export const isBharatAis140Model = (value) => {
    const normalized = String(value || '').trim().toLowerCase().replace(/[^a-z0-9]/g, '');
    return normalized.startsWith('bharat') && normalized.includes('ais140');
};

export const formatCustomerVehicleNo = (vehicle) => {
    if (!vehicle?.vehicle_no) {
        return '-';
    }

    return `${vehicle.vehicle_no}${vehicle.is_relay ? '-R' : ''}${vehicle.is_mines ? '-M' : ''}`;
};
