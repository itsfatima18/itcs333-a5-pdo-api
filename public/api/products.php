<?php
declare(strict_types=1);

/**
 * ITCS333 A5 starter — implement the products CRUD API per README contract.
 * Use db() from src/db.php and PREPARED STATEMENTS for all queries.
 */ 
require __DIR__ . '/../../src/db.php';

header('Content-Type: application/json; charset=utf-8');

function respond(int $code, $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Normalize DB row types (MySQL DECIMAL comes back as string). */
function shape(array $r): array
{
    return [
        'id'    => (int)$r['id'],
        'name'  => $r['name'],
        'price' => $r['price'] + 0,
        'stock' => (int)$r['stock'],
    ] + $r;
}

function findProduct(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM products WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ? shape($row) : null;
}

/** Returns [cleanData, errors]. */
function validate(array $in): array
{
    $errors = [];
    $clean = [];

    // name: required, 1-100 chars
    if (!isset($in['name']) || !is_string($in['name']) || trim($in['name']) === '') {
        $errors['name'] = 'required, 1-100 chars';
    } else {
        $name = trim($in['name']);
        if (mb_strlen($name) > 100) {
            $errors['name'] = 'required, 1-100 chars';
        } else {
            $clean['name'] = $name;
        }
    }

    // price: required, number >= 0
    $p = $in['price'] ?? null;
    if ($p === null || is_bool($p)
        || !(is_int($p) || is_float($p) || (is_string($p) && is_numeric($p)))
        || !is_finite((float)$p) || (float)$p < 0) {
        $errors['price'] = 'required, number >= 0';
    } else {
        $clean['price'] = $p + 0;
    }

    // stock: optional int >= 0 (default 0)
    if (!array_key_exists('stock', $in) || $in['stock'] === null) {
        $clean['stock'] = 0;
    } else {
        $s = $in['stock'];
        if (is_string($s) && preg_match('/^\d+$/', $s)) {
            $s = (int)$s;
        }
        if (!is_int($s) || $s < 0) {
            $errors['stock'] = 'optional, integer >= 0';
        } else {
            $clean['stock'] = $s;
        }
    }

    return [$clean, $errors];
}

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($data)) {
        respond(422, ['error' => 'validation', 'fields' => ['body' => 'invalid JSON object']]);
    }
    return $data;
}

try {
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'];

    // Parse ?id= (any non-digit value can never match a row -> 404, not 500)
    $id = null;
    if (isset($_GET['id'])) {
        $raw = $_GET['id'];
        if (!is_string($raw) || !ctype_digit($raw) || strlen($raw) > 18) {
            respond(404, ['error' => 'not found']);
        }
        $id = (int)$raw;
    }

    switch ($method) {
        case 'GET':
            if ($id === null) {
                $rows = $pdo->query('SELECT * FROM products ORDER BY id')->fetchAll();
                respond(200, array_map('shape', $rows));
            }
            $p = findProduct($pdo, $id);
            if ($p === null) {
                respond(404, ['error' => 'not found']);
            }
            respond(200, $p);
            break;

        case 'POST':
            [$clean, $errors] = validate(readJsonBody());
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $st = $pdo->prepare('INSERT INTO products (name, price, stock) VALUES (?, ?, ?)');
            $st->execute([$clean['name'], $clean['price'], $clean['stock']]);
            $newId = (int)$pdo->lastInsertId();
            respond(201, findProduct($pdo, $newId) ?? (['id' => $newId] + $clean));
            break;

        case 'PUT':
            if ($id === null) {
                respond(404, ['error' => 'not found']);
            }
            $existing = findProduct($pdo, $id);
            if ($existing === null) {
                respond(404, ['error' => 'not found']);
            }
            $body = readJsonBody();
            // partial updates: missing fields keep their current value
            $merged = [
                'name'  => $body['name']  ?? $existing['name'],
                'price' => $body['price'] ?? $existing['price'],
                'stock' => array_key_exists('stock', $body) ? $body['stock'] : $existing['stock'],
            ];
            [$clean, $errors] = validate($merged);
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $st = $pdo->prepare('UPDATE products SET name = ?, price = ?, stock = ? WHERE id = ?');
            $st->execute([$clean['name'], $clean['price'], $clean['stock'], $id]);
            respond(200, findProduct($pdo, $id));
            break;

        case 'DELETE':
            if ($id === null) {
                respond(404, ['error' => 'not found']);
            }
            $st = $pdo->prepare('DELETE FROM products WHERE id = ?');
            $st->execute([$id]);
            if ($st->rowCount() > 0) {
                respond(200, ['deleted' => true]);
            }
            respond(404, ['error' => 'not found']);
            break;

        default:
            header('Allow: GET, POST, PUT, DELETE');
            respond(405, ['error' => 'method not allowed']);
    }
} catch (Throwable $e) {
    respond(500, ['error' => 'server error']);
}