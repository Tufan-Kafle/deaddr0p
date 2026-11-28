-- DeadDrop Database Schema Design (MySQL / MariaDB)
-- Planned for XAMPP local dev & Raspberry Pi 4 deployment

CREATE DATABASE IF NOT EXISTS deaddrop_db;
USE deaddrop_db;

-- 1. Users Table (Stores registered users with hashed passwords)
CREATE TABLE users (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 2. Notes Table (Stores temporary encrypted notes & expiration rules)
CREATE TABLE notes (
    note_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    share_token VARCHAR(64) NOT NULL UNIQUE,
    title VARCHAR(100) NOT NULL,
    content TEXT NOT NULL,
    burn_after_reading BOOLEAN DEFAULT TRUE,
    expires_at DATETIME NULL,
    views_remaining INT DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    -- Foreign key: if a user is deleted, their notes automatically delete too
    FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
);

-- 3. Attachments Table (For Secure File Handling requirement)
CREATE TABLE attachments (
    attachment_id INT AUTO_INCREMENT PRIMARY KEY,
    note_id INT NOT NULL,
    original_filename VARCHAR(255) NOT NULL,
    stored_filename VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size INT NOT NULL,
    -- Foreign key: when a note self-destructs/deletes, its attachment row deletes too!
    FOREIGN KEY (note_id) REFERENCES notes(note_id) ON DELETE CASCADE
);