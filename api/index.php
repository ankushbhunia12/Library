<?php
// ============================================================
// Library Management System — PHP/XAMPP Backend API
// Place the entire `library_system` folder in:
//   C:\xampp\htdocs\library_system\
// Access the frontend at:
//   http://localhost/library_system/index.html
// ============================================================

require_once __DIR__ . '/config.php';

// ── CORS ─────────────────────────────────────────────────────
// Allow the frontend (served from same XAMPP) to call this API
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// ── ROUTER ───────────────────────────────────────────────────
$method = $_SERVER['REQUEST_METHOD'];
$uri    = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// Strip script path prefix so the router sees /api/...
// Supports both mod_rewrite (pretty URLs) and direct php calls
$base   = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
$path   = '/' . ltrim(substr($uri, strlen($base)), '/');

// Remove /api prefix if present
$path = preg_replace('#^/api#', '', $path);
$path = rtrim($path, '/') ?: '/';

try {
    route($method, $path);
} catch (PDOException $e) {
    respond(500, ['error' => 'Database error: ' . $e->getMessage()]);
} catch (Throwable $e) {
    respond(500, ['error' => $e->getMessage()]);
}

// ── ROUTE DISPATCHER ─────────────────────────────────────────
function route(string $method, string $path): void {
    // GET /stats
    if ($method === 'GET' && $path === '/stats') {
        getStats(); return;
    }

    // GET /books
    if ($method === 'GET' && $path === '/books') {
        getBooks(); return;
    }

    // POST /books
    if ($method === 'POST' && $path === '/books') {
        createBook(); return;
    }

    // PUT /books/{id}
    if ($method === 'PUT' && preg_match('#^/books/(\d+)$#', $path, $m)) {
        updateBook((int)$m[1]); return;
    }

    // DELETE /books/{id}
    if ($method === 'DELETE' && preg_match('#^/books/(\d+)$#', $path, $m)) {
        deleteBook((int)$m[1]); return;
    }

    // GET /issuances?active=true
    if ($method === 'GET' && $path === '/issuances') {
        getIssuances(); return;
    }

    // POST /issuances
    if ($method === 'POST' && $path === '/issuances') {
        createIssuance(); return;
    }

    // POST /issuances/{id}/return
    if ($method === 'POST' && preg_match('#^/issuances/(\d+)/return$#', $path, $m)) {
        returnBook((int)$m[1]); return;
    }

    // GET /history
    if ($method === 'GET' && $path === '/history') {
        getHistory(); return;
    }

    respond(404, ['error' => 'Endpoint not found: ' . $method . ' ' . $path]);
}

// ── STATS ────────────────────────────────────────────────────
function getStats(): void {
    $db = getDB();

    $totalBooks  = (int)$db->query('SELECT COUNT(*) FROM books')->fetchColumn();
    $totalCopies = (int)$db->query('SELECT COALESCE(SUM(copies),0) FROM books')->fetchColumn();

    // issued = active issuances count
    $totalIssued = (int)$db->query(
        'SELECT COUNT(*) FROM issuances WHERE returned_at IS NULL'
    )->fetchColumn();

    $available = $totalCopies - $totalIssued;

    // overdue = active issuances past due_date
    $overdue = (int)$db->query(
        "SELECT COUNT(*) FROM issuances WHERE returned_at IS NULL AND due_date < CURDATE()"
    )->fetchColumn();

    respond(200, [
        'total_books'  => $totalBooks,
        'total_copies' => $totalCopies,
        'total_issued' => $totalIssued,
        'available'    => max(0, $available),
        'overdue'      => $overdue,
    ]);
}

// ── BOOKS ────────────────────────────────────────────────────
function getBooks(): void {
    $db = getDB();

    // For each book compute: issued_count, available
    $sql = "
        SELECT
            b.*,
            COALESCE(i.issued_count, 0) AS issued_count,
            (b.copies - COALESCE(i.issued_count, 0)) AS available
        FROM books b
        LEFT JOIN (
            SELECT book_id, COUNT(*) AS issued_count
            FROM issuances
            WHERE returned_at IS NULL
            GROUP BY book_id
        ) i ON b.id = i.book_id
        ORDER BY b.id DESC
    ";

    $rows = $db->query($sql)->fetchAll();

    // Cast integers
    $rows = array_map(function($r) {
        $r['id']           = (int)$r['id'];
        $r['copies']       = (int)$r['copies'];
        $r['issued_count'] = (int)$r['issued_count'];
        $r['available']    = (int)$r['available'];
        return $r;
    }, $rows);

    respond(200, $rows);
}

function createBook(): void {
    $body = jsonBody();
    $title    = trim($body['title']    ?? '');
    $author   = trim($body['author']   ?? '');
    $isbn     = trim($body['isbn']     ?? '');
    $category = trim($body['category'] ?? 'Fiction');
    $copies   = max(1, (int)($body['copies'] ?? 1));

    if (!$title || !$author) {
        respond(400, ['error' => 'Title and author are required']);
    }

    $db  = getDB();
    $sql = 'INSERT INTO books (title, author, isbn, category, copies) VALUES (?, ?, ?, ?, ?)';
    $stmt = $db->prepare($sql);
    $stmt->execute([$title, $author, $isbn ?: null, $category, $copies]);
    $id = (int)$db->lastInsertId();

    respond(201, bookWithCounts($db, $id));
}

function updateBook(int $id): void {
    $body = jsonBody();
    $title    = trim($body['title']    ?? '');
    $author   = trim($body['author']   ?? '');
    $isbn     = trim($body['isbn']     ?? '');
    $category = trim($body['category'] ?? 'Fiction');
    $copies   = max(1, (int)($body['copies'] ?? 1));

    if (!$title || !$author) {
        respond(400, ['error' => 'Title and author are required']);
    }

    $db  = getDB();
    $sql = 'UPDATE books SET title=?, author=?, isbn=?, category=?, copies=? WHERE id=?';
    $stmt = $db->prepare($sql);
    $stmt->execute([$title, $author, $isbn ?: null, $category, $copies, $id]);

    if ($stmt->rowCount() === 0) {
        // Check if book exists at all
        $exists = $db->prepare('SELECT id FROM books WHERE id=?');
        $exists->execute([$id]);
        if (!$exists->fetch()) {
            respond(404, ['error' => 'Book not found']);
        }
    }

    respond(200, bookWithCounts($db, $id));
}

function deleteBook(int $id): void {
    $db   = getDB();
    $stmt = $db->prepare('DELETE FROM books WHERE id=?');
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        respond(404, ['error' => 'Book not found']);
    }
    respond(200, ['message' => 'Deleted']);
}

// Helper: fetch single book with issued_count and available
function bookWithCounts(PDO $db, int $id): array {
    $sql = "
        SELECT
            b.*,
            COALESCE(i.issued_count, 0) AS issued_count,
            (b.copies - COALESCE(i.issued_count, 0)) AS available
        FROM books b
        LEFT JOIN (
            SELECT book_id, COUNT(*) AS issued_count
            FROM issuances WHERE returned_at IS NULL GROUP BY book_id
        ) i ON b.id = i.book_id
        WHERE b.id = ?
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) respond(404, ['error' => 'Book not found']);
    $row['id']           = (int)$row['id'];
    $row['copies']       = (int)$row['copies'];
    $row['issued_count'] = (int)$row['issued_count'];
    $row['available']    = (int)$row['available'];
    return $row;
}

// ── ISSUANCES ────────────────────────────────────────────────
function getIssuances(): void {
    $db     = getDB();
    $active = isset($_GET['active']) && $_GET['active'] === 'true';

    $sql = "
        SELECT i.*, b.title AS book_title
        FROM issuances i
        JOIN books b ON b.id = i.book_id
    ";
    if ($active) {
        $sql .= ' WHERE i.returned_at IS NULL';
    }
    $sql .= ' ORDER BY i.id DESC';

    $rows = $db->query($sql)->fetchAll();
    $rows = array_map(fn($r) => array_merge($r, ['id' => (int)$r['id'], 'book_id' => (int)$r['book_id']]), $rows);
    respond(200, $rows);
}

function createIssuance(): void {
    $body     = jsonBody();
    $bookId   = (int)($body['book_id']    ?? 0);
    $member   = trim($body['member']      ?? '');
    $memberId = trim($body['member_id']   ?? '');
    $issueDate = trim($body['issue_date'] ?? '');
    $dueDate  = trim($body['due_date']    ?? '');

    if (!$bookId || !$member || !$memberId || !$issueDate || !$dueDate) {
        respond(400, ['error' => 'All fields are required']);
    }

    $db = getDB();

    // Check availability
    $book = bookWithCounts($db, $bookId);
    if ($book['available'] <= 0) {
        respond(400, ['error' => 'No copies available for this book']);
    }

    $stmt = $db->prepare(
        'INSERT INTO issuances (book_id, member, member_id, issue_date, due_date) VALUES (?,?,?,?,?)'
    );
    $stmt->execute([$bookId, $member, $memberId, $issueDate, $dueDate]);

    respond(201, ['message' => 'Book issued', 'id' => (int)$db->lastInsertId()]);
}

function returnBook(int $id): void {
    $db   = getDB();
    $stmt = $db->prepare(
        'UPDATE issuances SET returned_at=NOW() WHERE id=? AND returned_at IS NULL'
    );
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        respond(400, ['error' => 'Issuance not found or already returned']);
    }
    respond(200, ['message' => 'Returned']);
}

// ── HISTORY ──────────────────────────────────────────────────
function getHistory(): void {
    $db  = getDB();
    $sql = "
        SELECT i.*, b.title AS book_title
        FROM issuances i
        JOIN books b ON b.id = i.book_id
        ORDER BY i.id DESC
        LIMIT 200
    ";
    $rows = $db->query($sql)->fetchAll();
    $rows = array_map(fn($r) => array_merge($r, ['id' => (int)$r['id'], 'book_id' => (int)$r['book_id']]), $rows);
    respond(200, $rows);
}

// ── HELPERS ──────────────────────────────────────────────────
function jsonBody(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) return [];
    return $data;
}

function respond(int $status, mixed $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
