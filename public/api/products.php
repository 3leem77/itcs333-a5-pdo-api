<?php
declare(strict_types=1);

require_once __DIR__ . '/../../src/db.php';

header('Content-Type: application/json; charset=utf-8');

function respond(int $code, mixed $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function normalize(array $r): array
{
    return [
        'id'    => (int) $r['id'],
        'name'  => $r['name'],
        'price' => (float) $r['price'],
        'stock' => (int) $r['stock'],
    ];
}

function find_product(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
    $st->bindValue(':id', $id, PDO::PARAM_INT);
    $st->execute();
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ? normalize($row) : null;
}

/** null = no id given; 0 = id given but invalid (never matches a row). */
function parse_id(): ?int
{
    if (!array_key_exists('id', $_GET)) {
        return null;
    }
    $raw = $_GET['id'];
    if (!is_string($raw) || !ctype_digit($raw) || strlen($raw) > 18) {
        return 0;
    }
    return (int) $raw;
}

function validate(mixed $body, ?array $existing = null): array
{
    $errors = [];
    $clean  = [];

    if (!is_array($body) || ($body !== [] && array_is_list($body))) {
        return [[], ['body' => 'must be a JSON object']];
    }

    if (!array_key_exists('name', $body) || !is_string($body['name'])) {
        $errors['name'] = 'required, string 1-100 chars';
    } else {
        $name = trim($body['name']);
        $len  = mb_strlen($name);
        if ($len < 1 || $len > 100) {
            $errors['name'] = 'must be 1-100 characters';
        } else {
            $clean['name'] = $name;
        }
    }

    if (!array_key_exists('price', $body)
        || is_bool($body['price'])
        || !(is_int($body['price']) || is_float($body['price'])
             || (is_string($body['price']) && is_numeric($body['price'])))
    ) {
        $errors['price'] = 'required, number >= 0';
    } else {
        $price = (float) $body['price'];
        if (!is_finite($price) || $price < 0) {
            $errors['price'] = 'required, number >= 0';
        } else {
            $clean['price'] = $price;
        }
    }

    if (!array_key_exists('stock', $body) || $body['stock'] === null) {
        $clean['stock'] = $existing['stock'] ?? 0;
    } else {
        $s = $body['stock'];
        if (is_int($s) && $s >= 0) {
            $clean['stock'] = $s;
        } elseif (is_string($s) && ctype_digit($s) && strlen($s) <= 18) {
            $clean['stock'] = (int) $s;
        } else {
            $errors['stock'] = 'must be an integer >= 0';
        }
    }

    return [$clean, $errors];
}

function read_json_body(): mixed
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return json_last_error() === JSON_ERROR_NONE ? $data : null;
}

try {
    $pdo    = db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $id     = parse_id();

    switch ($method) {
        case 'GET':
            if ($id === null) {
                $rows = $pdo->query('SELECT id, name, price, stock FROM products ORDER BY id')
                            ->fetchAll(PDO::FETCH_ASSOC);
                respond(200, array_map('normalize', $rows));
            }
            $p = find_product($pdo, $id);
            $p ? respond(200, $p) : respond(404, ['error' => 'not found']);

        case 'POST':
            [$data, $errors] = validate(read_json_body());
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $st = $pdo->prepare('INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)');
            $st->execute([':name' => $data['name'], ':price' => $data['price'], ':stock' => $data['stock']]);
            $newId = (int) $pdo->lastInsertId();
            respond(201, find_product($pdo, $newId) ?? ['id' => $newId] + $data);

        case 'PUT':
            if ($id === null || $id === 0) {
                respond(404, ['error' => 'not found']);
            }
            $existing = find_product($pdo, $id);
            if (!$existing) {
                respond(404, ['error' => 'not found']);
            }
            [$data, $errors] = validate(read_json_body(), $existing);
            if ($errors) {
                respond(422, ['error' => 'validation', 'fields' => $errors]);
            }
            $st = $pdo->prepare('UPDATE products SET name = :name, price = :price, stock = :stock WHERE id = :id');
            $st->bindValue(':name', $data['name']);
            $st->bindValue(':price', $data['price']);
            $st->bindValue(':stock', $data['stock'], PDO::PARAM_INT);
            $st->bindValue(':id', $id, PDO::PARAM_INT);
            $st->execute();
            respond(200, find_product($pdo, $id));

        case 'DELETE':
            if ($id === null || $id === 0) {
                respond(404, ['error' => 'not found']);
            }
            $st = $pdo->prepare('DELETE FROM products WHERE id = :id');
            $st->bindValue(':id', $id, PDO::PARAM_INT);
            $st->execute();
            $st->rowCount() > 0 ? respond(200, ['deleted' => true]) : respond(404, ['error' => 'not found']);

        default:
            header('Allow: GET, POST, PUT, DELETE');
            respond(405, ['error' => 'method not allowed']);
    }
} catch (Throwable $e) {
    error_log($e->getMessage());
    respond(500, ['error' => 'server error']);
}
