-- V046 Sign in with an email (includes/login_directory.php): each login may have an email address — unique in the
-- shop, and (through the directory at LOGIN_DIRECTORY_URL) across all shops. The app's first sign-in step finds the
-- shop from it; the website and the app accept it in place of the username.
ALTER TABLE users ADD COLUMN email VARCHAR(150) NULL DEFAULT NULL AFTER username, ADD UNIQUE (email);
