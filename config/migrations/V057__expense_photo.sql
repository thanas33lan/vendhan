-- V057 An expense can keep a photo of its receipt (the app's Add expense → Receipt photo): JPEG, at most 1600 px.
ALTER TABLE expenses ADD COLUMN photo MEDIUMBLOB DEFAULT NULL;
