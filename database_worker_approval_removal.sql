UPDATE health_workers hw
JOIN users u ON u.email = hw.email AND u.role = 'Admin'
SET hw.status = 'approved'
WHERE u.status = 'Pending' AND hw.status = 'pending';

UPDATE users
SET status = 'Approved'
WHERE role = 'Admin' AND status = 'Pending';
