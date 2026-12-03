ALTER TABLE users
    MODIFY COLUMN status ENUM('Pending', 'Approved', 'Disapproved', 'Deactivated', 'Self-Deactivated') NULL
    DEFAULT 'Approved';

ALTER TABLE health_workers
    MODIFY COLUMN status ENUM('pending', 'approved', 'disapproved', 'deactivated', 'self_deactivated') NULL
    DEFAULT 'pending';
