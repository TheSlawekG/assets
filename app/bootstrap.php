<?php
declare(strict_types=1);

function assets_env(string $key, ?string $default = null): ?string
{
    static $values = null;
    if ($values === null) {
        $values = $_ENV;
        $path = dirname(__DIR__) . '/.env';
        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if (!str_starts_with($line, '#') && str_contains($line, '=')) {
                    [$name, $value] = explode('=', $line, 2);
                    $values[trim($name)] = trim($value);
                }
            }
        }
    }
    return $values[$key] ?? getenv($key) ?: $default;
}
function assets_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dsn = assets_env('DB_DSN');
    if (!$dsn) throw new RuntimeException('Database configuration is unavailable.');
    $pdo = new PDO($dsn, (string) assets_env('DB_USER'), (string) assets_env('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}
function assets_uuid(): string { return bin2hex(random_bytes(4)) . '-' . bin2hex(random_bytes(2)) . '-' . bin2hex(random_bytes(2)) . '-' . bin2hex(random_bytes(2)) . '-' . bin2hex(random_bytes(6)); }
function assets_uuid_bin(string $id): string { if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) throw new InvalidArgumentException('Invalid identifier.'); return hex2bin(str_replace('-', '', $id)); }
function assets_uuid_text(string $id): string { return substr(bin2hex($id),0,8).'-'.substr(bin2hex($id),8,4).'-'.substr(bin2hex($id),12,4).'-'.substr(bin2hex($id),16,4).'-'.substr(bin2hex($id),20); }

function assets_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name((string) assets_env('SESSION_NAME', 'gcuk_assets'));
    session_set_cookie_params(['httponly' => true, 'secure' => assets_env('COOKIE_SECURE', '1') === '1', 'samesite' => 'Lax', 'path' => '/']);
    session_start();
}

function assets_user(): array
{
    assets_start_session();
    $user = $_SESSION['assets_user'] ?? null;
    if (is_array($user) && isset($user['id'], $user['role'])) return $user;
    if (assets_env('APP_ENV', 'production') === 'development') return ['id' => 'development-user', 'name' => 'Development User', 'role' => 'compliance_manager'];
    throw new RuntimeException('Authentication required.');
}

function assets_require_role(string ...$allowed): array
{
    $user = assets_user();
    if (!in_array($user['role'], $allowed, true)) throw new RuntimeException('You are not authorised to perform this action.');
    return $user;
}

function assets_csrf_token(): string { assets_start_session(); if (!isset($_SESSION['assets_csrf'])) $_SESSION['assets_csrf']=bin2hex(random_bytes(32)); return (string)$_SESSION['assets_csrf']; }
function assets_require_csrf(): void { $token=(string)($_SERVER['HTTP_X_CSRF_TOKEN']??''); if($token===''||!hash_equals(assets_csrf_token(),$token)) throw new RuntimeException('Invalid request token.'); }

function assets_audit(PDO $pdo, string $actor, string $action, string $type, string $id, array $details = []): void
{
    $stmt = $pdo->prepare('INSERT INTO audit_log (actor_id,action,entity_type,entity_id,details) VALUES (?,?,?,?,?)');
    $stmt->execute([$actor, $action, $type, $id, json_encode($details, JSON_THROW_ON_ERROR)]);
}

function assets_audit_change(PDO $pdo, string $actor, string $action, string $type, string $id, ?array $before, ?array $after): void
{
    assets_audit($pdo, $actor, $action, $type, $id, array_filter(['before' => $before, 'after' => $after], static fn ($value) => $value !== null));
}

function assets_transaction(PDO $pdo, callable $operation): mixed
{
    $pdo->beginTransaction();
    try {
        $result = $operation();
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function assets_enqueue_notification(PDO $pdo, string $event, ?int $recipientEmployeeId, array $payload): void
{
    $key = hash('sha256', $event.'|'.($payload['asset_id'] ?? '').'|'.($payload['item_id'] ?? '').'|'.microtime(true));
    $stmt = $pdo->prepare('INSERT INTO notification_outbox(delivery_key,event_type,recipient_employee_id,payload,next_attempt_at) VALUES(?,?,?,?,UTC_TIMESTAMP())');
    $stmt->execute([$key, $event, $recipientEmployeeId, json_encode($payload, JSON_THROW_ON_ERROR)]);
}

function assets_date(array $input, string $key, bool $required = false): ?string
{
    $value = assets_string($input, $key, 10, $required);
    if ($value === null) return null;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) throw new InvalidArgumentException("$key must be a valid date.");
    return $value;
}

function assets_json(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Cache-Control: no-store');
    if ($status === 204) exit;
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit;
}

function assets_input(): array
{
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) throw new InvalidArgumentException('A JSON request body is required.');
    return $body;
}

function assets_string(array $input, string $key, int $max, bool $required = false): ?string
{
    $value = trim((string) ($input[$key] ?? ''));
    if ($required && $value === '') throw new InvalidArgumentException("$key is required.");
    if ($value === '') return null;
    $length = function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    if ($length > $max) throw new InvalidArgumentException("$key is too long.");
    return $value;
}
