-- ============================================================
-- Library Management System — Database Setup
-- Run this in phpMyAdmin or MySQL CLI before starting
-- ============================================================

CREATE DATABASE IF NOT EXISTS library_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE library_db;

-- ── BOOKS ────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS books (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  title       VARCHAR(255) NOT NULL,
  author      VARCHAR(255) NOT NULL,
  isbn        VARCHAR(50)  DEFAULT NULL,
  category    VARCHAR(100) DEFAULT 'Fiction',
  copies      INT          NOT NULL DEFAULT 1,
  created_at  DATETIME     DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- ── ISSUANCES ────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS issuances (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  book_id     INT          NOT NULL,
  member      VARCHAR(255) NOT NULL,
  member_id   VARCHAR(100) NOT NULL,
  issue_date  DATE         NOT NULL,
  due_date    DATE         NOT NULL,
  returned_at DATETIME     DEFAULT NULL,
  created_at  DATETIME     DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ── SAMPLE DATA ──────────────────────────────────────────────
INSERT INTO books (title, author, isbn, category, copies) VALUES
('The Great Gatsby',        'F. Scott Fitzgerald', '978-0743273565', 'Fiction',     3),
('A Brief History of Time', 'Stephen Hawking',     '978-0553380163', 'Science',     2),
('Sapiens',                 'Yuval Noah Harari',   '978-0062316097', 'History',     4),
('Clean Code',              'Robert C. Martin',    '978-0132350884', 'Technology',  2),
('To Kill a Mockingbird',   'Harper Lee',          '978-0061935466', 'Fiction',     3);
