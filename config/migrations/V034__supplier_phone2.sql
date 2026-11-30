-- V034 A second phone number for a supplier (e.g. the office and the salesman).
ALTER TABLE suppliers ADD COLUMN phone2 VARCHAR(20) DEFAULT NULL AFTER phone;
