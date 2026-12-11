<?php
/**
 * Plugin Name: Modo Comments
 * Description: Kompletny system komentarzy dla Modo CMS: komentarze gości i zalogowanych, odpowiedzi, moderacja, captcha, powiadomienia e-mail i narzędzia prywatności.
 * Version: 1.2.0
 * Author: multicolor-rgb
 * Author URI: https://ko-fi.com/multicolorplugins
 * Plugin URI: https://github.com/ModoCMS-Plugins/plugin-modo-comments
 * Text Domain: modo-comments
 *
 * @package ModoComments
 */

declare(strict_types=1);

if (!defined('MODO_COMMENTS_VERSION')) {
    define('MODO_COMMENTS_VERSION', '1.2.0');
    define('MODO_COMMENTS_ID', 'modo-comments');
    define('MODO_COMMENTS_DIR', __DIR__);
}

/**
 * Tiny translation layer for Modo Comments.
 *
 * The plugin keeps its own dictionaries so it can be installed without editing
 * the core language files. Admin screens use the admin language, the frontend
 * uses the current document language.
 */
if (!class_exists('ModoComments_I18n')) {

    final class ModoComments_I18n
    {
        /** @var array<string,array<string,string>> */
        private static array $dictionaries = [];

        /** @var array<string,bool> */
        private static array $loaded = [];

        public static function locale(): string
        {
            if (defined('IN_ADMIN') && IN_ADMIN === true && class_exists('\Core\I18n')) {
                return (string)\Core\I18n::getAdminLocale();
            }

            if (class_exists('\Core\I18n')) {
                return (string)\Core\I18n::getLocale();
            }

            return 'en';
        }

        /** @return array<string,string> */
        private static function dictionary(string $locale): array
        {
            $locale = strtolower((string)preg_replace('/[^a-z0-9_-]/i', '', $locale));
            if ($locale === '') {
                $locale = 'en';
            }

            if (isset(self::$loaded[$locale])) {
                return self::$dictionaries[$locale] ?? [];
            }

            $data = [];
            $directories = [
                MODO_COMMENTS_DIR . '/assets/lang/',
                MODO_COMMENTS_DIR . '/lang/',
            ];

            foreach ($directories as $directory) {
                $file = $directory . $locale . '.php';
                if (is_file($file)) {
                    $tmp = include $file;
                    if (is_array($tmp)) {
                        $data = $tmp;
                    }
                    break;
                }
            }

            if ($locale !== 'en') {
                foreach ($directories as $directory) {
                    $file = $directory . 'en.php';
                    if (is_file($file)) {
                        $tmp = include $file;
                        if (is_array($tmp)) {
                            $data += $tmp;
                        }
                        break;
                    }
                }
            }

            self::$loaded[$locale] = true;
            self::$dictionaries[$locale] = $data;

            return $data;
        }

        /** @param array<int,string|int|float> $args */
        public static function t(string $key, array $args = []): string
        {
            $dictionary = self::dictionary(self::locale());
            $value = isset($dictionary[$key]) && is_string($dictionary[$key]) && $dictionary[$key] !== ''
                ? $dictionary[$key]
                : $key;

            if ($args !== []) {
                try {
                    $value = vsprintf($value, $args);
                } catch (\Throwable $e) {
                    $value = $key;
                }
            }

            return $value;
        }

        /** @param array<int,string|int|float> $args */
        public static function e(string $key, array $args = []): void
        {
            echo htmlspecialchars(self::t($key, $args), ENT_QUOTES, 'UTF-8');
        }

        /** Polish-aware "N comments" label. */
        public static function countLabel(int $count): string
        {
            $locale = self::locale();
            $isPolish = str_starts_with($locale, 'pl');

            if ($count === 1) {
                return self::t('comment_count_one', [$count]);
            }

            if ($isPolish) {
                $mod10 = $count % 10;
                $mod100 = $count % 100;
                if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14)) {
                    return self::t('comment_count_few', [$count]);
                }
                return self::t('comment_count_many', [$count]);
            }

            return self::t('comment_count_other', [$count]);
        }

        /** @return array<string,string> */
        public static function jsStrings(): array
        {
            return [
                'reply'      => self::t('Reply'),
                'cancel'     => self::t('Cancel'),
                'replyingTo' => self::t('Replying to %s'),
                'sending'    => self::t('Sending...'),
                'confirm'    => self::t('Are you sure?'),
            ];
        }
    }
}

/**
 * Database layer for Modo Comments.
 *
 * Every query is a prepared statement. Tables are created lazily so the plugin
 * works immediately after activation without an install wizard.
 */
if (!class_exists('ModoComments_Repo')) {

    final class ModoComments_Repo
    {
        private const STATUSES = ['pending', 'approved', 'spam', 'trash'];

        private static bool $schemaChecked = false;

        private static function db(): ?\PDO
        {
            try {
                return \Core\Database::getConnection();
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: database connection failed');
                return null;
            }
        }

        public static function statuses(): array
        {
            return self::STATUSES;
        }

        public static function ensureTables(): void
        {
            if (self::$schemaChecked) {
                return;
            }
            self::$schemaChecked = true;

            $db = self::db();
            if (!$db) {
                return;
            }

            try {
                $db->exec("CREATE TABLE IF NOT EXISTS modo_comments (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    page_id INTEGER NOT NULL,
                    parent_id INTEGER NOT NULL DEFAULT 0,
                    depth INTEGER NOT NULL DEFAULT 0,
                    user_id INTEGER,
                    author_name TEXT NOT NULL,
                    author_email TEXT NOT NULL DEFAULT '',
                    author_url TEXT,
                    content TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'pending',
                    notify INTEGER NOT NULL DEFAULT 0,
                    ip_hash TEXT,
                    ip_address TEXT,
                    user_agent TEXT,
                    spam_reason TEXT,
                    reported INTEGER NOT NULL DEFAULT 0,
                    privacy_accepted INTEGER NOT NULL DEFAULT 0,
                    privacy_version TEXT,
                    privacy_accepted_at DATETIME,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    approved_at DATETIME,
                    approved_by INTEGER
                )");

                $db->exec("CREATE INDEX IF NOT EXISTS idx_mc_page_status ON modo_comments(page_id, status, created_at)");
                $db->exec("CREATE INDEX IF NOT EXISTS idx_mc_parent ON modo_comments(parent_id)");
                $db->exec("CREATE INDEX IF NOT EXISTS idx_mc_status ON modo_comments(status)");
                $db->exec("CREATE INDEX IF NOT EXISTS idx_mc_email ON modo_comments(author_email)");
                $db->exec("CREATE INDEX IF NOT EXISTS idx_mc_user ON modo_comments(user_id)");

                $db->exec("CREATE TABLE IF NOT EXISTS modo_comment_page_settings (
                    page_id INTEGER PRIMARY KEY,
                    comments_enabled INTEGER NOT NULL DEFAULT 1,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
                )");

                self::ensureColumns($db);
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: schema creation failed');
            }
        }

        private static function ensureColumns(\PDO $db): void
        {
            try {
                $columns = [];
                foreach ($db->query('PRAGMA table_info(modo_comments)') as $row) {
                    $columns[(string)$row['name']] = true;
                }

                $additions = [
                    'depth'       => 'INTEGER NOT NULL DEFAULT 0',
                    'notify'      => 'INTEGER NOT NULL DEFAULT 0',
                    'reported'    => 'INTEGER NOT NULL DEFAULT 0',
                    'spam_reason' => 'TEXT',
                    'ip_hash'     => 'TEXT',
                    'ip_address'  => 'TEXT',
                    'user_agent'  => 'TEXT',
                    'approved_at' => 'DATETIME',
                    'approved_by' => 'INTEGER',
                    'privacy_accepted' => 'INTEGER NOT NULL DEFAULT 0',
                    'privacy_version' => 'TEXT',
                    'privacy_accepted_at' => 'DATETIME',
                ];

                foreach ($additions as $name => $definition) {
                    if (!isset($columns[$name])) {
                        $db->exec('ALTER TABLE modo_comments ADD COLUMN ' . $name . ' ' . $definition);
                    }
                }
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: schema upgrade failed');
            }
        }

        /** @return array<string,mixed>|null */
        public static function findPage(int $pageId): ?array
        {
            $db = self::db();
            if (!$db || $pageId <= 0) {
                return null;
            }

            try {
                $stmt = $db->prepare("
                    SELECT p.*, u.username AS author_name
                    FROM pages p
                    LEFT JOIN users u ON u.id = p.author_id
                    WHERE p.id = :id AND p.deleted_at IS NULL
                    LIMIT 1
                ");
                $stmt->execute([':id' => $pageId]);
                $row = $stmt->fetch();

                return $row ?: null;
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: page lookup failed');
                return null;
            }
        }

        /** @return array<string,mixed>|null */
        public static function find(int $id): ?array
        {
            $db = self::db();
            if (!$db || $id <= 0) {
                return null;
            }

            try {
                $stmt = $db->prepare("
                    SELECT c.*, p.title AS page_title, p.slug AS page_slug, p.type AS page_type,
                           p.status AS page_status, p.deleted_at AS page_deleted_at
                    FROM modo_comments c
                    LEFT JOIN pages p ON p.id = c.page_id
                    WHERE c.id = :id
                    LIMIT 1
                ");
                $stmt->execute([':id' => $id]);
                $row = $stmt->fetch();

                return $row ?: null;
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: comment lookup failed');
                return null;
            }
        }

        /**
         * @param array<string,mixed> $data
         */
        public static function create(array $data): int
        {
            $db = self::db();
            if (!$db) {
                return 0;
            }

            $status = in_array((string)($data['status'] ?? 'pending'), self::STATUSES, true)
                ? (string)$data['status']
                : 'pending';

            try {
                $stmt = $db->prepare("
                    INSERT INTO modo_comments
                        (page_id, parent_id, depth, user_id, author_name, author_email, author_url,
                         content, status, notify, ip_hash, ip_address, user_agent, spam_reason,
                         reported, privacy_accepted, privacy_version, privacy_accepted_at,
                         approved_at, approved_by)
                    VALUES
                        (:page_id, :parent_id, :depth, :user_id, :author_name, :author_email, :author_url,
                         :content, :status, :notify, :ip_hash, :ip_address, :user_agent, :spam_reason,
                         :reported, :privacy_accepted, :privacy_version, :privacy_accepted_at,
                         :approved_at, :approved_by)
                ");

                $approvedAt = $status === 'approved' ? date('Y-m-d H:i:s') : null;
                $approvedBy = $status === 'approved' ? (int)($data['approved_by'] ?? 0) : null;
                if ($approvedBy === 0) {
                    $approvedBy = null;
                }

                $stmt->execute([
                    ':page_id'      => (int)$data['page_id'],
                    ':parent_id'    => (int)($data['parent_id'] ?? 0),
                    ':depth'        => max(0, (int)($data['depth'] ?? 0)),
                    ':user_id'      => !empty($data['user_id']) ? (int)$data['user_id'] : null,
                    ':author_name'  => (string)$data['author_name'],
                    ':author_email' => (string)($data['author_email'] ?? ''),
                    ':author_url'   => (string)($data['author_url'] ?? ''),
                    ':content'      => (string)$data['content'],
                    ':status'       => $status,
                    ':notify'       => !empty($data['notify']) ? 1 : 0,
                    ':ip_hash'      => (string)($data['ip_hash'] ?? ''),
                    ':ip_address'   => (string)($data['ip_address'] ?? ''),
                    ':user_agent'   => (string)($data['user_agent'] ?? ''),
                    ':spam_reason'  => (string)($data['spam_reason'] ?? ''),
                    ':reported'     => !empty($data['reported']) ? 1 : 0,
                    ':privacy_accepted' => !empty($data['privacy_accepted']) ? 1 : 0,
                    ':privacy_version' => (string)($data['privacy_version'] ?? ''),
                    ':privacy_accepted_at' => !empty($data['privacy_accepted']) ? date('Y-m-d H:i:s') : null,
                    ':approved_at'  => $approvedAt,
                    ':approved_by'  => $approvedBy,
                ]);

                return (int)$db->lastInsertId();
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: comment insert failed');
                return 0;
            }
        }

        /**
         * @param array<string,mixed> $data
         */
        public static function update(int $id, array $data, ?int $actorId = null): bool
        {
            $db = self::db();
            if (!$db || $id <= 0) {
                return false;
            }

            $allowed = ['author_name', 'author_email', 'author_url', 'content', 'status', 'notify', 'spam_reason', 'reported', 'privacy_accepted', 'privacy_version'];
            $sets = [];
            $params = [':id' => $id];

            foreach ($allowed as $field) {
                if (!array_key_exists($field, $data)) {
                    continue;
                }

                $value = $data[$field];
                if ($field === 'status') {
                    $value = in_array((string)$value, self::STATUSES, true) ? (string)$value : 'pending';
                } elseif (in_array($field, ['notify', 'reported', 'privacy_accepted'], true)) {
                    $value = !empty($value) ? 1 : 0;
                } else {
                    $value = (string)$value;
                }

                $sets[] = $field . ' = :' . $field;
                $params[':' . $field] = $value;
            }

            if ($sets === []) {
                return false;
            }

            $sets[] = 'updated_at = CURRENT_TIMESTAMP';

            if (isset($data['status'])) {
                if ((string)$data['status'] === 'approved') {
                    $sets[] = 'approved_at = COALESCE(approved_at, CURRENT_TIMESTAMP)';
                    $sets[] = 'approved_by = :approved_by';
                    $params[':approved_by'] = $actorId;
                } else {
                    $sets[] = 'approved_at = NULL';
                    $sets[] = 'approved_by = NULL';
                }
            }

            try {
                $stmt = $db->prepare('UPDATE modo_comments SET ' . implode(', ', $sets) . ' WHERE id = :id');
                $stmt->execute($params);
                return true;
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: comment update failed');
                return false;
            }
        }

        public static function setStatus(int $id, string $status, ?int $actorId = null): bool
        {
            if (!in_array($status, self::STATUSES, true)) {
                return false;
            }

            return self::update($id, ['status' => $status], $actorId);
        }

        /** @param array<int,int> $ids */
        public static function bulkStatus(array $ids, string $status, ?int $actorId = null): int
        {
            if (!in_array($status, self::STATUSES, true)) {
                return 0;
            }

            $count = 0;
            foreach (self::normalizeIds($ids) as $id) {
                if (self::setStatus($id, $status, $actorId)) {
                    $count++;
                }
            }
            return $count;
        }

        /** @param array<int,int> $ids */
        public static function deleteMany(array $ids): int
        {
            $count = 0;
            foreach (self::normalizeIds($ids) as $id) {
                if (self::delete($id)) {
                    $count++;
                }
            }
            return $count;
        }

        public static function delete(int $id): bool
        {
            $db = self::db();
            if (!$db || $id <= 0) {
                return false;
            }

            try {
                // Keep the thread readable: replies become top-level comments.
                $db->prepare("UPDATE modo_comments SET parent_id = 0, depth = 0 WHERE parent_id = :id")
                    ->execute([':id' => $id]);
                $db->prepare("DELETE FROM modo_comments WHERE id = :id")
                    ->execute([':id' => $id]);
                return true;
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: comment delete failed');
                return false;
            }
        }

        public static function deleteByStatus(string $status): int
        {
            if (!in_array($status, self::STATUSES, true)) {
                return 0;
            }

            $db = self::db();
            if (!$db) {
                return 0;
            }

            try {
                $stmt = $db->prepare("SELECT id FROM modo_comments WHERE status = :status");
                $stmt->execute([':status' => $status]);
                $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []);
                return self::deleteMany($ids);
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: bulk delete failed');
                return 0;
            }
        }

        public static function deleteByEmail(string $email): int
        {
            $email = strtolower(trim($email));
            if ($email === '') {
                return 0;
            }

            $db = self::db();
            if (!$db) {
                return 0;
            }

            try {
                $stmt = $db->prepare("SELECT id FROM modo_comments WHERE LOWER(author_email) = :email");
                $stmt->execute([':email' => $email]);
                $ids = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []);
                return self::deleteMany($ids);
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: delete by e-mail failed');
                return 0;
            }
        }

        public static function purgeAll(): void
        {
            $db = self::db();
            if (!$db) {
                return;
            }
            try {
                $db->exec("DELETE FROM modo_comments");
                $db->exec("DELETE FROM modo_comment_page_settings");
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: purge failed');
            }
        }

        /** @return array<int,array<string,mixed>> */
        public static function approvedForPage(int $pageId, string $order = 'asc'): array
        {
            $db = self::db();
            if (!$db || $pageId <= 0) {
                return [];
            }

            $direction = strtolower($order) === 'desc' ? 'DESC' : 'ASC';

            try {
                $stmt = $db->prepare("
                    SELECT c.*
                    FROM modo_comments c
                    WHERE c.page_id = :page_id AND c.status = 'approved'
                    ORDER BY c.created_at " . $direction . ", c.id " . $direction . "
                ");
                $stmt->execute([':page_id' => $pageId]);
                return $stmt->fetchAll() ?: [];
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: approved comments query failed');
                return [];
            }
        }

        public static function countApproved(int $pageId): int
        {
            $db = self::db();
            if (!$db || $pageId <= 0) {
                return 0;
            }

            try {
                $stmt = $db->prepare("SELECT COUNT(*) FROM modo_comments WHERE page_id = :page_id AND status = 'approved'");
                $stmt->execute([':page_id' => $pageId]);
                return (int)$stmt->fetchColumn();
            } catch (\Throwable $e) {
                return 0;
            }
        }

        public static function pendingCount(): int
        {
            $db = self::db();
            if (!$db) {
                return 0;
            }

            try {
                return (int)$db->query("SELECT COUNT(*) FROM modo_comments WHERE status = 'pending'")->fetchColumn();
            } catch (\Throwable $e) {
                return 0;
            }
        }

        /** @return array<string,int> */
        public static function statusCounts(): array
        {
            $counts = ['all' => 0, 'pending' => 0, 'approved' => 0, 'spam' => 0, 'trash' => 0];
            $db = self::db();
            if (!$db) {
                return $counts;
            }

            try {
                foreach ($db->query("SELECT status, COUNT(*) AS total FROM modo_comments GROUP BY status") as $row) {
                    $status = (string)$row['status'];
                    if (isset($counts[$status])) {
                        $counts[$status] = (int)$row['total'];
                    }
                    $counts['all'] += (int)$row['total'];
                }
            } catch (\Throwable $e) {
                // ignore
            }

            return $counts;
        }

        /**
         * @param array<string,mixed> $filters
         * @return array<int,array<string,mixed>>
         */
        public static function adminList(array $filters, int $limit = 50, int $offset = 0): array
        {
            $db = self::db();
            if (!$db) {
                return [];
            }

            [$where, $params] = self::adminWhere($filters);
            $order = strtolower((string)($filters['order'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

            try {
                $sql = "SELECT c.*, p.title AS page_title, p.slug AS page_slug, p.type AS page_type, p.parent_id AS page_parent_id
                        FROM modo_comments c
                        LEFT JOIN pages p ON p.id = c.page_id
                        WHERE " . implode(' AND ', $where) . "
                        ORDER BY c.created_at " . $order . ", c.id " . $order . "
                        LIMIT :limit OFFSET :offset";
                $stmt = $db->prepare($sql);
                foreach ($params as $key => $value) {
                    $stmt->bindValue($key, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
                }
                $stmt->bindValue(':limit', max(1, $limit), \PDO::PARAM_INT);
                $stmt->bindValue(':offset', max(0, $offset), \PDO::PARAM_INT);
                $stmt->execute();
                return $stmt->fetchAll() ?: [];
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: admin list failed');
                return [];
            }
        }

        /** @param array<string,mixed> $filters */
        public static function countAdmin(array $filters): int
        {
            $db = self::db();
            if (!$db) {
                return 0;
            }

            [$where, $params] = self::adminWhere($filters);

            try {
                $stmt = $db->prepare("SELECT COUNT(*) FROM modo_comments c WHERE " . implode(' AND ', $where));
                foreach ($params as $key => $value) {
                    $stmt->bindValue($key, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
                }
                $stmt->execute();
                return (int)$stmt->fetchColumn();
            } catch (\Throwable $e) {
                return 0;
            }
        }

        /**
         * @param array<string,mixed> $filters
         * @return array{0:array<int,string>,1:array<string,mixed>}
         */
        private static function adminWhere(array $filters): array
        {
            $where = ['1 = 1'];
            $params = [];

            $status = (string)($filters['status'] ?? '');
            if (in_array($status, self::STATUSES, true)) {
                $where[] = 'c.status = :status';
                $params[':status'] = $status;
            }

            $pageId = (int)($filters['page_id'] ?? 0);
            if ($pageId > 0) {
                $where[] = 'c.page_id = :page_id';
                $params[':page_id'] = $pageId;
            }

            $query = trim((string)($filters['q'] ?? ''));
            if ($query !== '') {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);
                $where[] = "(c.author_name LIKE :q ESCAPE '\\' OR c.author_email LIKE :q ESCAPE '\\' OR c.content LIKE :q ESCAPE '\\')";
                $params[':q'] = '%' . $escaped . '%';
            }

            $from = trim((string)($filters['date_from'] ?? ''));
            if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
                $where[] = 'c.created_at >= :date_from';
                $params[':date_from'] = $from . ' 00:00:00';
            }

            $to = trim((string)($filters['date_to'] ?? ''));
            if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
                $where[] = 'c.created_at <= :date_to';
                $params[':date_to'] = $to . ' 23:59:59';
            }

            return [$where, $params];
        }

        /** @return array<int,array<string,mixed>> */
        public static function pagesWithComments(): array
        {
            $db = self::db();
            if (!$db) {
                return [];
            }

            try {
                return $db->query("
                    SELECT p.id, p.title, p.type
                    FROM pages p
                    WHERE p.id IN (SELECT DISTINCT page_id FROM modo_comments)
                      AND p.deleted_at IS NULL
                    ORDER BY p.title ASC
                ")->fetchAll() ?: [];
            } catch (\Throwable $e) {
                return [];
            }
        }

        /** @return array<int,array<string,mixed>> */
        public static function recentApproved(int $limit = 5): array
        {
            $db = self::db();
            if (!$db) {
                return [];
            }

            $limit = max(1, min(50, $limit));

            try {
                $stmt = $db->prepare("
                    SELECT c.*, p.title AS page_title, p.slug AS page_slug, p.type AS page_type, p.parent_id AS page_parent_id
                    FROM modo_comments c
                    INNER JOIN pages p ON p.id = c.page_id
                    WHERE c.status = 'approved'
                      AND p.status = 'published'
                      AND p.deleted_at IS NULL
                    ORDER BY c.created_at DESC, c.id DESC
                    LIMIT :limit
                ");
                $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
                $stmt->execute();
                return $stmt->fetchAll() ?: [];
            } catch (\Throwable $e) {
                return [];
            }
        }

        /** @return array<int,array<string,mixed>> */
        public static function forPage(int $pageId, int $limit = 10): array
        {
            $db = self::db();
            if (!$db || $pageId <= 0) {
                return [];
            }

            $limit = max(1, min(100, $limit));

            try {
                $stmt = $db->prepare("
                    SELECT c.*
                    FROM modo_comments c
                    WHERE c.page_id = :page_id
                    ORDER BY c.created_at DESC, c.id DESC
                    LIMIT :limit
                ");
                $stmt->bindValue(':page_id', $pageId, \PDO::PARAM_INT);
                $stmt->bindValue(':limit', $limit, \PDO::PARAM_INT);
                $stmt->execute();
                return $stmt->fetchAll() ?: [];
            } catch (\Throwable $e) {
                return [];
            }
        }

        public static function pageEnabled(int $pageId): ?string
        {
            $db = self::db();
            if (!$db || $pageId <= 0) {
                return null;
            }

            try {
                $stmt = $db->prepare("SELECT comments_enabled FROM modo_comment_page_settings WHERE page_id = :page_id LIMIT 1");
                $stmt->execute([':page_id' => $pageId]);
                $value = $stmt->fetchColumn();
                return $value === false ? null : ((int)$value === 1 ? '1' : '0');
            } catch (\Throwable $e) {
                return null;
            }
        }

        public static function setPageEnabled(int $pageId, string $value): void
        {
            $db = self::db();
            if (!$db || $pageId <= 0) {
                return;
            }

            $enabled = $value === '0' ? 0 : 1;

            try {
                $stmt = $db->prepare("
                    INSERT INTO modo_comment_page_settings (page_id, comments_enabled)
                    VALUES (:page_id, :enabled)
                    ON CONFLICT(page_id) DO UPDATE SET
                        comments_enabled = :enabled2,
                        updated_at = CURRENT_TIMESTAMP
                ");
                $stmt->execute([
                    ':page_id'  => $pageId,
                    ':enabled'  => $enabled,
                    ':enabled2' => $enabled,
                ]);
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: page setting save failed');
            }
        }

        /**
         * Resolves a valid reply parent, clamping to the configured depth.
         *
         * @return array{id:int,depth:int}|null
         */
        public static function parentContext(int $pageId, int $parentId, int $maxDepth): ?array
        {
            if ($parentId <= 0) {
                return ['id' => 0, 'depth' => 0];
            }

            $maxDepth = max(1, $maxDepth);
            $current = self::find($parentId);
            if (!$current) {
                return null;
            }
            if ((int)$current['page_id'] !== $pageId || (string)$current['status'] !== 'approved') {
                return null;
            }

            $guard = 0;
            while ($current && (int)$current['depth'] >= $maxDepth && (int)$current['parent_id'] > 0 && $guard < 20) {
                $current = self::find((int)$current['parent_id']);
                $guard++;
            }

            if (!$current) {
                return ['id' => 0, 'depth' => 0];
            }

            $depth = (int)$current['depth'] + 1;
            if ($depth > $maxDepth) {
                return ['id' => 0, 'depth' => 0];
            }

            return ['id' => (int)$current['id'], 'depth' => $depth];
        }

        public static function duplicateExists(int $pageId, string $email, string $content): bool
        {
            $db = self::db();
            if (!$db || $email === '' || $content === '') {
                return false;
            }

            try {
                $stmt = $db->prepare("
                    SELECT COUNT(*) FROM modo_comments
                    WHERE page_id = :page_id
                      AND LOWER(author_email) = :email
                      AND content = :content
                      AND created_at >= datetime('now', '-10 minutes')
                ");
                $stmt->execute([
                    ':page_id' => $pageId,
                    ':email'   => strtolower($email),
                    ':content' => $content,
                ]);
                return (int)$stmt->fetchColumn() > 0;
            } catch (\Throwable $e) {
                return false;
            }
        }

        public static function cleanup(int $retentionDays = 90): int
        {
            $db = self::db();
            if (!$db) {
                return 0;
            }

            $removed = 0;
            $retentionDays = max(1, min(3650, $retentionDays));

            try {
                $stmt = $db->prepare("
                    DELETE FROM modo_comments
                    WHERE status IN ('spam', 'trash')
                      AND created_at < datetime('now', :window)
                ");
                $stmt->execute([':window' => '-' . $retentionDays . ' days']);
                $removed += $stmt->rowCount();

                $stmt = $db->prepare("
                    UPDATE modo_comments
                    SET ip_hash = NULL, ip_address = NULL, user_agent = NULL
                    WHERE created_at < datetime('now', :window)
                      AND (ip_hash IS NOT NULL OR ip_address IS NOT NULL OR user_agent IS NOT NULL)
                ");
                $stmt->execute([':window' => '-' . $retentionDays . ' days']);

                $stmt = $db->prepare("
                    DELETE FROM modo_comments
                    WHERE page_id NOT IN (SELECT id FROM pages)
                ");
                $stmt->execute();
                $removed += $stmt->rowCount();

                $db->exec("DELETE FROM modo_comment_page_settings WHERE page_id NOT IN (SELECT id FROM pages)");
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: cleanup failed');
            }

            return $removed;
        }

        /** @param array<int,mixed> $ids @return array<int,int> */
        private static function normalizeIds(array $ids): array
        {
            $clean = [];
            foreach (array_slice($ids, 0, 500) as $id) {
                $id = (int)$id;
                if ($id > 0) {
                    $clean[$id] = $id;
                }
            }
            return array_values($clean);
        }
    }
}

/**
 * Captcha and lightweight content heuristics.
 */
if (!class_exists('ModoComments_Spam')) {

    final class ModoComments_Spam
    {
        /** @var array<string,bool> */
        private static array $scriptsDone = [];

        public static function mode(): string
        {
            $mode = ModoComments::opt('captcha_mode', 'auto');

            if ($mode === 'auto') {
                foreach (['hcaptcha', 'recaptcha', 'turnstile'] as $provider) {
                    if (self::configured($provider)) {
                        return $provider;
                    }
                }
                return 'own';
            }

            if (!in_array($mode, ['none', 'own', 'hcaptcha', 'recaptcha', 'turnstile'], true)) {
                return 'own';
            }

            if (in_array($mode, ['hcaptcha', 'recaptcha', 'turnstile'], true) && !self::configured($mode)) {
                return 'own';
            }

            return $mode;
        }

        public static function configured(string $provider): bool
        {
            return match ($provider) {
                'hcaptcha'  => ModoComments::opt('hcaptcha_site') !== '' && ModoComments::opt('hcaptcha_secret') !== '',
                'recaptcha' => ModoComments::opt('recaptcha_site') !== '' && ModoComments::opt('recaptcha_secret') !== '',
                'turnstile' => ModoComments::opt('turnstile_site') !== '' && ModoComments::opt('turnstile_secret') !== '',
                default     => false,
            };
        }

        public static function render(int $pageId, int $ts): string
        {
            $mode = self::mode();
            $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

            if ($mode === 'none') {
                return '';
            }

            if ($mode === 'hcaptcha') {
                $site = ModoComments::opt('hcaptcha_site');
                if ($site !== '' && ModoComments::opt('hcaptcha_secret') !== '') {
                    return '<div class="modo-comments__captcha"><div class="h-captcha" data-sitekey="' . $esc($site) . '"></div></div>'
                        . self::scriptHtml('hcaptcha');
                }
                $mode = 'own';
            } elseif ($mode === 'recaptcha') {
                $site = ModoComments::opt('recaptcha_site');
                if ($site !== '' && ModoComments::opt('recaptcha_secret') !== '') {
                    if (ModoComments::opt('recaptcha_version', 'v2') === 'v3') {
                        return '<div class="modo-comments__captcha"><input type="hidden" name="g-recaptcha-response" value=""></div>'
                            . self::scriptHtml('recaptcha');
                    }

                    return '<div class="modo-comments__captcha"><div class="g-recaptcha" data-sitekey="' . $esc($site) . '"></div></div>'
                        . self::scriptHtml('recaptcha');
                }
                $mode = 'own';
            } elseif ($mode === 'turnstile') {
                $site = ModoComments::opt('turnstile_site');
                if ($site !== '' && ModoComments::opt('turnstile_secret') !== '') {
                    return '<div class="modo-comments__captcha"><div class="cf-turnstile" data-sitekey="' . $esc($site) . '" data-theme="auto"></div></div>'
                        . self::scriptHtml('turnstile');
                }
                $mode = 'own';
            }

            if ($mode === 'own') {
                $data = self::renderOwnData($pageId, $ts);
                return (string)($data['html'] ?? '');
            }

            return '';
        }

        /**
         * Builds the built-in captcha. Image captcha is used when GD is
         * available; otherwise the math question is a safe fallback.
         *
         * @return array{style:string,token?:string,image?:string,length?:int,html:string}
         */
        public static function renderOwnData(int $pageId, ?int $ts = null): array
        {
            $ts = $ts ?? time();

            if (self::ownStyle() === 'image' && self::gdAvailable()) {
                $length = max(4, min(6, ModoComments::int('own_length', 5)));
                $code = self::randomCode($length);
                $image = self::imageData($code);

                if ($image !== null) {
                    $nonce = bin2hex(random_bytes(16));
                    $expires = time() + max(60, min(3600, ModoComments::int('own_ttl', 900)));
                    self::storeCaptcha($nonce, $code, $pageId, $expires);
                    $token = $nonce . '.' . $expires . '.' . self::captchaSignature($nonce, $pageId, $expires);
                    $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

                    $html = '<div class="modo-comments__captcha modo-comments__captcha--own modo-comments__captcha--image" data-mcmt-captcha>'
                        . '<label class="modo-comments__label" for="modo-comment-answer">'
                        . $esc(ModoComments::t('Type the characters from the image'))
                        . ' <span class="modo-comments__req">*</span></label>'
                        . '<div class="modo-comments__captcha-row">'
                        . '<img class="modo-comments__captcha-image" data-mcmt-captcha-image src="' . $esc($image) . '" alt="' . $esc(ModoComments::t('Captcha image')) . '" width="220" height="70">'
                        . '<button type="button" class="modo-comments__captcha-refresh" data-mcmt-captcha-refresh aria-label="' . $esc(ModoComments::t('Refresh captcha')) . '" title="' . $esc(ModoComments::t('Refresh captcha')) . '">&#8635;</button>'
                        . '</div>'
                        . '<input type="hidden" name="modo_comment_own_token" value="' . $esc($token) . '">'
                        . '<input class="modo-comments__input" id="modo-comment-answer" type="text" name="modo_comment_own_answer" value="" maxlength="' . $length . '" autocomplete="off" autocapitalize="characters" spellcheck="false" required>'
                        . '<div class="modo-comments__hint">' . $esc(ModoComments::t('Letters are not case-sensitive.')) . '</div>'
                        . '</div>';

                    return [
                        'style'  => 'image',
                        'token'  => $token,
                        'image'  => $image,
                        'length' => $length,
                        'html'   => $html,
                    ];
                }
            }

            $a = random_int(1, 9);
            $b = random_int(1, 9);
            $sum = $a + $b;
            $token = hash_hmac('sha256', 'own|' . $pageId . '|' . $sum . '|' . $ts, ModoComments::secret());
            $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

            $html = '<div class="modo-comments__captcha modo-comments__captcha--own">'
                . '<label class="modo-comments__label" for="modo-comment-answer">'
                . $esc(sprintf(ModoComments::t('What is %d + %d?'), $a, $b))
                . ' <span class="modo-comments__req">*</span></label>'
                . '<input type="hidden" name="modo_comment_own_token" value="' . $esc($token) . '">'
                . '<input class="modo-comments__input" id="modo-comment-answer" type="text" inputmode="numeric" autocomplete="off" name="modo_comment_own_answer" required>'
                . '</div>';

            return [
                'style' => 'math',
                'html'  => $html,
            ];
        }

        private static function ownStyle(): string
        {
            $style = ModoComments::opt('own_style', 'auto');
            if ($style === 'image' || $style === 'auto') {
                return self::gdAvailable() ? 'image' : 'math';
            }
            return 'math';
        }

        private static function gdAvailable(): bool
        {
            return extension_loaded('gd') && function_exists('imagecreatetruecolor') && function_exists('imagepng');
        }

        private static function randomCode(int $length): string
        {
            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
            $max = strlen($alphabet) - 1;
            $code = '';
            for ($i = 0; $i < $length; $i++) {
                $code .= $alphabet[random_int(0, $max)];
            }
            return $code;
        }

        private static function captchaSignature(string $nonce, int $pageId, int $expires): string
        {
            return hash_hmac('sha256', 'own2|' . $nonce . '|' . $pageId . '|' . $expires, ModoComments::secret());
        }

        private static function storeCaptcha(string $nonce, string $code, int $pageId, int $expires): void
        {
            $store = $_SESSION['mcmt_captchas'] ?? [];
            if (!is_array($store)) {
                $store = [];
            }

            $now = time();
            foreach ($store as $key => $entry) {
                if (!is_array($entry) || (int)($entry['expires'] ?? 0) < $now) {
                    unset($store[$key]);
                }
            }

            $store[$nonce] = [
                'code'     => strtoupper($code),
                'page_id'  => $pageId,
                'expires'  => $expires,
                'created'  => $now,
                'attempts' => 0,
            ];

            if (count($store) > 20) {
                uasort($store, static fn(array $a, array $b): int => (int)($a['created'] ?? 0) <=> (int)($b['created'] ?? 0));
                $store = array_slice($store, -20, null, true);
            }

            $_SESSION['mcmt_captchas'] = $store;
        }

        private static function imageData(string $code): ?string
        {
            if (!self::gdAvailable()) {
                return null;
            }

            $width = 220;
            $height = 70;
            $image = imagecreatetruecolor($width, $height);
            if ($image === false) {
                return null;
            }

            $bg = imagecolorallocate($image, random_int(238, 255), random_int(238, 255), random_int(238, 255));
            imagefilledrectangle($image, 0, 0, $width, $height, $bg);

            for ($i = 0; $i < 7; $i++) {
                $color = imagecolorallocate($image, random_int(130, 200), random_int(130, 200), random_int(130, 200));
                imageline(
                    $image,
                    random_int(0, $width),
                    random_int(0, $height),
                    random_int(0, $width),
                    random_int(0, $height),
                    $color
                );
            }

            for ($i = 0; $i < 220; $i++) {
                $color = imagecolorallocate($image, random_int(120, 210), random_int(120, 210), random_int(120, 210));
                imagesetpixel($image, random_int(0, $width - 1), random_int(0, $height - 1), $color);
            }

            $length = strlen($code);
            $step = (int)floor(($width - 40) / max(1, $length));
            $x = 20;
            $font = 5;
            $charWidth = imagefontwidth($font);
            $charHeight = imagefontheight($font);

            for ($i = 0; $i < $length; $i++) {
                $color = imagecolorallocate($image, random_int(10, 85), random_int(10, 85), random_int(10, 85));
                $y = (int)(($height - $charHeight) / 2) + random_int(-5, 5);
                imagestring($image, $font, $x + random_int(-2, 2), $y, $code[$i], $color);
                $x += $step;
            }

            for ($i = 0; $i < 4; $i++) {
                $color = imagecolorallocate($image, random_int(110, 190), random_int(110, 190), random_int(110, 190));
                imagearc(
                    $image,
                    random_int(-20, $width),
                    random_int(-20, $height),
                    random_int(30, 120),
                    random_int(20, 80),
                    random_int(0, 360),
                    random_int(0, 360),
                    $color
                );
            }

            $border = imagecolorallocate($image, random_int(150, 210), random_int(150, 210), random_int(150, 210));
            imagerectangle($image, 0, 0, $width - 1, $height - 1, $border);

            ob_start();
            imagepng($image, null, 6);
            $png = (string)ob_get_clean();
            // imagedestroy() is a no-op since PHP 8.0 and deprecated in 8.5.

            if ($png === '') {
                return null;
            }

            return 'data:image/png;base64,' . base64_encode($png);
        }

        private static function verifyOwn(int $pageId, int $ts): string
        {
            $token = trim((string)($_POST['modo_comment_own_token'] ?? ''));
            $answer = trim((string)($_POST['modo_comment_own_answer'] ?? ''));
            $generic = ModoComments::t('Captcha verification failed. Please try again.');

            // Legacy math token (64 hex characters).
            if (!str_contains($token, '.')) {
                if ($answer === '' || !ctype_digit($answer)) {
                    return $generic;
                }

                $expected = hash_hmac('sha256', 'own|' . $pageId . '|' . (int)$answer . '|' . $ts, ModoComments::secret());
                return hash_equals($expected, $token) ? '' : $generic;
            }

            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return $generic;
            }

            [$nonce, $expiresRaw, $signature] = $parts;
            $expires = (int)$expiresRaw;
            if ($expires < time() || $nonce === '' || $signature === '') {
                return $generic;
            }

            $expected = self::captchaSignature($nonce, $pageId, $expires);
            if (!hash_equals($expected, $signature)) {
                return $generic;
            }

            $store = $_SESSION['mcmt_captchas'] ?? [];
            if (!is_array($store) || !isset($store[$nonce]) || !is_array($store[$nonce])) {
                return $generic;
            }

            $entry = $store[$nonce];
            if ((int)($entry['page_id'] ?? 0) !== $pageId || (int)($entry['expires'] ?? 0) !== $expires) {
                return $generic;
            }

            if ((int)($entry['attempts'] ?? 0) >= 5) {
                unset($store[$nonce]);
                $_SESSION['mcmt_captchas'] = $store;
                return $generic;
            }

            $normalized = strtoupper((string)preg_replace('/[^A-Z0-9]/', '', strtoupper($answer)));
            $expectedCode = strtoupper((string)($entry['code'] ?? ''));

            if ($normalized !== '' && $expectedCode !== '' && hash_equals($expectedCode, $normalized)) {
                unset($store[$nonce]);
                $_SESSION['mcmt_captchas'] = $store;
                return '';
            }

            $store[$nonce]['attempts'] = (int)($entry['attempts'] ?? 0) + 1;
            if ($store[$nonce]['attempts'] >= 5) {
                unset($store[$nonce]);
            }
            $_SESSION['mcmt_captchas'] = $store;

            return $generic;
        }

        private static function scriptHtml(string $provider): string
        {
            if (isset(self::$scriptsDone[$provider])) {
                return '';
            }
            self::$scriptsDone[$provider] = true;

            if ($provider === 'hcaptcha') {
                return '<script src="https://js.hcaptcha.com/1/api.js" async defer></script>';
            }

            if ($provider === 'turnstile') {
                return '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
            }

            if ($provider === 'recaptcha') {
                if (ModoComments::opt('recaptcha_version', 'v2') === 'v3') {
                    $site = ModoComments::opt('recaptcha_site');
                    $siteJson = json_encode($site, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                    return '<script src="https://www.google.com/recaptcha/api.js?render=' . rawurlencode($site) . '" async defer></script>'
                        . '<script>(function(){'
                        . 'var form=document.getElementById("modo-comment-form");if(!form)return;'
                        . 'form.addEventListener("submit",function(e){'
                        . 'if(form.dataset.recaptchaBusy==="1")return;'
                        . 'var input=form.querySelector("[name=\\"g-recaptcha-response\\"]");'
                        . 'if(input&&input.value)return;'
                        . 'if(typeof grecaptcha==="undefined")return;'
                        . 'e.preventDefault();'
                        . 'grecaptcha.ready(function(){grecaptcha.execute(' . $siteJson . ',{action:"modo_comments"}).then(function(token){'
                        . 'if(input)input.value=token;form.dataset.recaptchaBusy="1";form.submit();'
                        . '});});'
                        . '});})();</script>';
                }

                return '<script src="https://www.google.com/recaptcha/api.js" async defer></script>';
            }

            return '';
        }

        /** @return string Error message or empty string when valid. */
        public static function verify(int $pageId, int $ts): string
        {
            $mode = self::mode();
            if ($mode === 'none') {
                return '';
            }

            if ($mode === 'own') {
                return self::verifyOwn($pageId, $ts);
            }

            $ip = class_exists('\Core\Security') ? \Core\Security::clientIp() : '';

            if ($mode === 'hcaptcha') {
                $secret = ModoComments::opt('hcaptcha_secret');
                $response = trim((string)($_POST['h-captcha-response'] ?? ''));
                if ($secret === '' || $response === '') {
                    return ModoComments::t('Captcha verification failed. Please try again.');
                }

                $result = self::httpPost('https://hcaptcha.com/siteverify', [
                    'secret'   => $secret,
                    'response' => $response,
                    'remoteip' => $ip,
                ]);

                return is_array($result) && !empty($result['success'])
                    ? ''
                    : ModoComments::t('Captcha verification failed. Please try again.');
            }

            if ($mode === 'recaptcha') {
                $secret = ModoComments::opt('recaptcha_secret');
                $response = trim((string)($_POST['g-recaptcha-response'] ?? ''));
                if ($secret === '' || $response === '') {
                    return ModoComments::t('Captcha verification failed. Please try again.');
                }

                $result = self::httpPost('https://www.google.com/recaptcha/api/siteverify', [
                    'secret'   => $secret,
                    'response' => $response,
                    'remoteip' => $ip,
                ]);

                if (!is_array($result) || empty($result['success'])) {
                    return ModoComments::t('Captcha verification failed. Please try again.');
                }

                if (ModoComments::opt('recaptcha_version', 'v2') === 'v3') {
                    $score = (float)($result['score'] ?? 0);
                    $threshold = (float)ModoComments::opt('recaptcha_score', '0.5');
                    if ($score < $threshold) {
                        return ModoComments::t('Captcha verification failed. Please try again.');
                    }
                }

                return '';
            }

            if ($mode === 'turnstile') {
                $secret = ModoComments::opt('turnstile_secret');
                $response = trim((string)($_POST['cf-turnstile-response'] ?? ''));
                if ($secret === '' || $response === '') {
                    return ModoComments::t('Captcha verification failed. Please try again.');
                }

                $result = self::httpPost('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret'   => $secret,
                    'response' => $response,
                    'remoteip' => $ip,
                ]);

                return is_array($result) && !empty($result['success'])
                    ? ''
                    : ModoComments::t('Captcha verification failed. Please try again.');
            }

            return '';
        }

        /**
         * Checks content heuristics. A positive result means "store as spam",
         * not "reject": the visitor still sees a normal thank-you message.
         *
         * @return array{spam:bool,reason:string}
         */
        public static function contentFlags(string $name, string $url, string $content): array
        {
            $maxLinks = ModoComments::int('moderate_links', 2);
            $linkCount = preg_match_all('~https?://~i', $content . ' ' . $url);
            if ($maxLinks >= 0 && $linkCount > $maxLinks) {
                return ['spam' => true, 'reason' => 'too_many_links'];
            }

            $blocked = ModoComments::opt('blocked_words');
            if ($blocked !== '') {
                $lines = preg_split('/\r\n|\r|\n/', $blocked) ?: [];
                $haystack = mb_strtolower($name . "\n" . $url . "\n" . $content, 'UTF-8');
                foreach ($lines as $line) {
                    $word = trim($line);
                    if ($word === '') {
                        continue;
                    }
                    if (mb_strpos($haystack, mb_strtolower($word, 'UTF-8')) !== false) {
                        return ['spam' => true, 'reason' => 'blocked_word'];
                    }
                }
            }

            return ['spam' => false, 'reason' => ''];
        }

        /** @return array<string,mixed>|null */
        private static function httpPost(string $url, array $data): ?array
        {
            $body = http_build_query($data);
            $raw = null;

            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                if ($ch !== false) {
                    curl_setopt_array($ch, [
                        CURLOPT_POST           => true,
                        CURLOPT_POSTFIELDS     => $body,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_TIMEOUT        => 8,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_SSL_VERIFYHOST => 2,
                    ]);
                    $raw = curl_exec($ch);
                    if ($raw === false) {
                        $raw = null;
                    }
                    curl_close($ch);
                }
            } elseif (ini_get('allow_url_fopen')) {
                $context = stream_context_create([
                    'http' => [
                        'method'  => 'POST',
                        'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
                        'content' => $body,
                        'timeout' => 8,
                    ],
                ]);
                $raw = @file_get_contents($url, false, $context);
            }

            if (!is_string($raw) || $raw === '') {
                return null;
            }

            $json = json_decode($raw, true);
            return is_array($json) ? $json : null;
        }
    }
}

/**
 * E-mail notifications. All messages go through Core\Mailer, so the global
 * SMTP/PHP-mail configuration from Modo CMS is used automatically.
 */
if (!class_exists('ModoComments_Mail')) {

    final class ModoComments_Mail
    {
        public static function adminNew(array $comment, array $page): bool
        {
            if (!ModoComments::bool('notify_admin')) {
                return false;
            }

            $to = trim(ModoComments::opt('notify_email'));
            if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $to = ModoComments::adminEmail();
            }
            if ($to === '') {
                return false;
            }

            $pending = (string)($comment['status'] ?? '') === 'pending';
            $subject = sprintf(
                ModoComments::t($pending ? '[%s] New comment awaiting moderation' : '[%s] New comment'),
                ModoComments::siteName()
            );

            $body = self::rows([
                ModoComments::t('Author')   => (string)$comment['author_name'],
                ModoComments::t('E-mail')   => (string)$comment['author_email'],
                ModoComments::t('Page')     => (string)($page['title'] ?? ''),
                ModoComments::t('Date')     => self::date((string)$comment['created_at']),
            ]);

            $body .= '<div style="margin-top:18px;padding:14px 16px;background:#f8fafc;border:1px solid #e2e8f0;border-left:3px solid #2563eb;border-radius:8px;">'
                . '<div style="font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#64748b;">' . self::esc(ModoComments::t('Comment')) . '</div>'
                . '<div style="margin-top:6px;font-size:15px;line-height:1.65;color:#111827;white-space:pre-wrap;">' . nl2br(self::esc((string)$comment['content'])) . '</div>'
                . '</div>';

            $buttons = '<a href="' . self::esc(ModoComments::moderationUrl('approve', (int)$comment['id'])) . '" style="display:inline-block;margin:4px 6px 4px 0;padding:11px 18px;background:#16a34a;color:#fff;text-decoration:none;border-radius:8px;font-size:14px;font-weight:600;">' . self::esc(ModoComments::t('Approve')) . '</a>'
                . '<a href="' . self::esc(ModoComments::moderationUrl('spam', (int)$comment['id'])) . '" style="display:inline-block;margin:4px 6px 4px 0;padding:11px 18px;background:#dc2626;color:#fff;text-decoration:none;border-radius:8px;font-size:14px;font-weight:600;">' . self::esc(ModoComments::t('Mark as spam')) . '</a>'
                . '<a href="' . self::esc(ModoComments::moderationUrl('trash', (int)$comment['id'])) . '" style="display:inline-block;margin:4px 0;padding:11px 18px;background:#475569;color:#fff;text-decoration:none;border-radius:8px;font-size:14px;font-weight:600;">' . self::esc(ModoComments::t('Move to trash')) . '</a>';

            $pageUrl = ModoComments::absoluteUrl(ModoComments::pageUrl($page));
            $html = self::wrap(
                $pending ? ModoComments::t('New comment awaiting moderation') : ModoComments::t('New comment'),
                ModoComments::t('A new comment was posted on your site.'),
                $body,
                $buttons,
                '<a href="' . self::esc($pageUrl) . '" style="color:#2563eb;text-decoration:none;">' . self::esc(ModoComments::t('View page')) . '</a>'
                . ' &nbsp;·&nbsp; <a href="' . self::esc(ModoComments::adminAbsoluteUrl('plugins.php?id=' . ModoComments::ID)) . '" style="color:#2563eb;text-decoration:none;">' . self::esc(ModoComments::t('Open moderation panel')) . '</a>'
            );

            $replyTo = '';
            if (ModoComments::bool('reply_to_commenter')) {
                $email = trim((string)($comment['author_email'] ?? ''));
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $replyTo = $email;
                }
            }

            return self::send($to, $subject, $html, $replyTo);
        }

        public static function approved(array $comment, array $page): bool
        {
            if (!ModoComments::bool('notify_commenter')) {
                return false;
            }

            $to = trim((string)($comment['author_email'] ?? ''));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                return false;
            }

            $subject = sprintf(ModoComments::t('[%s] Your comment has been approved'), ModoComments::siteName());
            $pageUrl = ModoComments::absoluteUrl(ModoComments::pageUrl($page));

            $body = '<p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#374151;">'
                . self::esc(sprintf(ModoComments::t('Hello %s,'), (string)$comment['author_name'])) . '</p>'
                . '<p style="margin:0 0 18px;font-size:15px;line-height:1.65;color:#374151;">'
                . self::esc(ModoComments::t('Your comment has been approved and is now visible.')) . '</p>'
                . '<div style="padding:14px 16px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:15px;line-height:1.65;color:#111827;white-space:pre-wrap;">'
                . nl2br(self::esc((string)$comment['content'])) . '</div>';

            $html = self::wrap(
                ModoComments::t('Your comment has been approved'),
                (string)($page['title'] ?? ''),
                $body,
                '<a href="' . self::esc($pageUrl . '#comment-' . (int)$comment['id']) . '" style="display:inline-block;padding:11px 18px;background:#2563eb;color:#fff;text-decoration:none;border-radius:8px;font-size:14px;font-weight:600;">' . self::esc(ModoComments::t('View comment')) . '</a>',
                ''
            );

            return self::send($to, $subject, $html);
        }

        public static function reply(array $comment, array $parent, array $page): bool
        {
            if (!ModoComments::bool('notify_parent') || empty($parent['notify'])) {
                return false;
            }

            $to = trim((string)($parent['author_email'] ?? ''));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                return false;
            }

            $subject = sprintf(ModoComments::t('[%s] New reply to your comment'), ModoComments::siteName());
            $pageUrl = ModoComments::absoluteUrl(ModoComments::pageUrl($page));

            $body = '<p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#374151;">'
                . self::esc(sprintf(ModoComments::t('Hello %s,'), (string)$parent['author_name'])) . '</p>'
                . '<p style="margin:0 0 16px;font-size:15px;line-height:1.65;color:#374151;">'
                . self::esc(sprintf(ModoComments::t('%s replied to your comment.'), (string)$comment['author_name'])) . '</p>'
                . '<div style="padding:14px 16px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:15px;line-height:1.65;color:#111827;white-space:pre-wrap;">'
                . nl2br(self::esc((string)$comment['content'])) . '</div>'
                . '<p style="margin:16px 0 0;font-size:13px;color:#64748b;">'
                . '<a href="' . self::esc(ModoComments::unsubscribeUrl((int)$parent['id'])) . '" style="color:#64748b;">' . self::esc(ModoComments::t('Unsubscribe from replies')) . '</a></p>';

            $html = self::wrap(
                ModoComments::t('New reply to your comment'),
                (string)($page['title'] ?? ''),
                $body,
                '<a href="' . self::esc($pageUrl . '#comment-' . (int)$comment['id']) . '" style="display:inline-block;padding:11px 18px;background:#2563eb;color:#fff;text-decoration:none;border-radius:8px;font-size:14px;font-weight:600;">' . self::esc(ModoComments::t('View reply')) . '</a>',
                ''
            );

            return self::send($to, $subject, $html);
        }

        public static function report(array $comment, array $page): bool
        {
            $to = trim(ModoComments::opt('notify_email'));
            if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                $to = ModoComments::adminEmail();
            }
            if ($to === '') {
                return false;
            }

            $subject = sprintf(ModoComments::t('[%s] A comment has been reported'), ModoComments::siteName());
            $body = self::rows([
                ModoComments::t('Author') => (string)$comment['author_name'],
                ModoComments::t('Page')   => (string)($page['title'] ?? ''),
                ModoComments::t('Date')   => self::date((string)$comment['created_at']),
            ])
                . '<div style="margin-top:18px;padding:14px 16px;background:#fff7ed;border:1px solid #fed7aa;border-left:3px solid #f97316;border-radius:8px;font-size:15px;line-height:1.65;color:#111827;white-space:pre-wrap;">'
                . nl2br(self::esc((string)$comment['content'])) . '</div>';

            $html = self::wrap(
                ModoComments::t('A comment has been reported'),
                (string)($page['title'] ?? ''),
                $body,
                '<a href="' . self::esc(ModoComments::adminAbsoluteUrl('plugins.php?id=' . ModoComments::ID . '&mcmt_view=list&mcmt_status=pending')) . '" style="display:inline-block;padding:11px 18px;background:#2563eb;color:#fff;text-decoration:none;border-radius:8px;font-size:14px;font-weight:600;">' . self::esc(ModoComments::t('Open moderation panel')) . '</a>',
                ''
            );

            return self::send($to, $subject, $html);
        }

        /** Sends a reply notification when a previously pending reply is approved. */
        public static function maybeReplyOnApproval(array $comment, array $page): void
        {
            $parentId = (int)($comment['parent_id'] ?? 0);
            if ($parentId <= 0) {
                return;
            }

            $parent = ModoComments_Repo::find($parentId);
            if ($parent) {
                self::reply($comment, $parent, $page);
            }
        }

        public static function sendTest(string $to): bool
        {
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
                return false;
            }

            $html = self::wrap(
                ModoComments::t('Modo Comments test message'),
                ModoComments::t('This is a test message from the Modo Comments plugin.'),
                '<p style="margin:0;font-size:15px;line-height:1.65;color:#374151;">'
                . self::esc(ModoComments::t('If you can read this, e-mail delivery works.')) . '</p>',
                '',
                ''
            );

            return self::send($to, sprintf(ModoComments::t('[%s] Modo Comments test message'), ModoComments::siteName()), $html);
        }

        private static function send(string $to, string $subject, string $html, string $replyTo = ''): bool
        {
            try {
                $subject = str_replace(["\r", "\n"], '', $subject);
                $options = [
                    'html'      => true,
                    'from_name' => ModoComments::siteName(),
                ];

                $from = trim(ModoComments::opt('from_email'));
                if ($from !== '' && filter_var($from, FILTER_VALIDATE_EMAIL)) {
                    $options['from_email'] = $from;
                }

                if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                    $options['reply_to'] = $replyTo;
                }

                if (class_exists('\Core\Mailer')) {
                    $ok = \Core\Mailer::send($to, $subject, $html, $options);
                    if (!$ok) {
                        ModoComments::logMessage('E-mail delivery failed: ' . \Core\Mailer::lastError());
                    }
                    return (bool)$ok;
                }

                // Fallback for unusual environments without the core Mailer.
                $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
                $host = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)$host) ?: 'localhost';
                $fromEmail = (string)($options['from_email'] ?? ('no-reply@' . $host));
                if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
                    $fromEmail = 'no-reply@' . $host;
                }

                $headers = [
                    'MIME-Version: 1.0',
                    'Content-Type: text/html; charset=UTF-8',
                    'From: ' . $fromEmail,
                ];
                if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                    $headers[] = 'Reply-To: ' . $replyTo;
                }

                $ok = @mail($to, $subject, $html, implode("\r\n", $headers));
                if (!$ok) {
                    ModoComments::logMessage('PHP mail() returned false.');
                }
                return (bool)$ok;
            } catch (\Throwable $e) {
                ModoComments::log($e, 'Modo Comments: e-mail send failed');
                return false;
            }
        }

        /** @param array<string,string> $rows */
        private static function rows(array $rows): string
        {
            $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">';
            foreach ($rows as $label => $value) {
                $html .= '<tr>'
                    . '<td style="padding:9px 12px 9px 0;border-bottom:1px solid #e2e8f0;width:32%;font-size:11px;line-height:1.5;letter-spacing:.06em;text-transform:uppercase;font-weight:700;color:#64748b;vertical-align:top;">' . self::esc($label) . '</td>'
                    . '<td style="padding:9px 0;border-bottom:1px solid #e2e8f0;font-size:14px;line-height:1.6;color:#111827;vertical-align:top;word-break:break-word;">' . self::esc($value) . '</td>'
                    . '</tr>';
            }
            $html .= '</table>';
            return $html;
        }

        private static function wrap(string $title, string $subtitle, string $body, string $buttons, string $footer): string
        {
            $site = ModoComments::siteName();
            $footer = $footer !== '' ? $footer : self::esc(ModoComments::t('Sent by Modo Comments.'));

            return '<!DOCTYPE html><html lang="' . self::esc(ModoComments_I18n::locale()) . '"><head>'
                . '<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>' . self::esc($title) . '</title></head>'
                . '<body style="margin:0;padding:0;background:#eef1f5;">'
                . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#eef1f5;">'
                . '<tr><td align="center" style="padding:28px 12px;">'
                . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border:1px solid #e2e8f0;border-radius:16px;overflow:hidden;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;">'
                . '<tr><td style="height:5px;background:#2563eb;font-size:0;line-height:0;">&nbsp;</td></tr>'
                . '<tr><td style="padding:26px 30px 4px;">'
                . '<div style="font-size:11px;line-height:1.4;letter-spacing:.1em;text-transform:uppercase;color:#64748b;font-weight:700;">' . self::esc($site) . '</div>'
                . '<h1 style="margin:10px 0 6px;font-size:22px;line-height:1.3;color:#111827;font-weight:700;">' . self::esc($title) . '</h1>'
                . ($subtitle !== '' ? '<p style="margin:0;font-size:14px;line-height:1.6;color:#4b5563;">' . self::esc($subtitle) . '</p>' : '')
                . '</td></tr>'
                . '<tr><td style="padding:18px 30px 8px;font-size:15px;line-height:1.65;color:#374151;">' . $body . '</td></tr>'
                . ($buttons !== '' ? '<tr><td style="padding:8px 30px 22px;">' . $buttons . '</td></tr>' : '<tr><td style="height:12px;"></td></tr>')
                . '<tr><td style="padding:16px 30px;background:#f9fafb;border-top:1px solid #e2e8f0;font-size:12px;line-height:1.6;color:#64748b;">'
                . self::esc(sprintf(ModoComments::t('Sent by %s.'), $site))
                . '<br><span style="color:#94a3b8;">' . $footer . '</span>'
                . '</td></tr>'
                . '</table></td></tr></table></body></html>';
        }

        private static function date(string $value): string
        {
            $timestamp = strtotime($value);
            return $timestamp !== false ? date('d.m.Y H:i', $timestamp) : $value;
        }

        private static function esc(string $value): string
        {
            return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        }
    }
}

/**
 * Frontend rendering, form submission and public request handlers.
 */
if (!class_exists('ModoComments_Frontend')) {

    final class ModoComments_Frontend
    {
        private static bool $cssDone = false;
        private static bool $jsDone = false;
        private static bool $rendered = false;
        private static bool $autoAppended = false;

        public static function init(): void
        {
            self::handleEarlyRequests();

            \Core\Hooks::addFilter('the_content', [self::class, 'shortcodes'], 20);
            \Core\Hooks::addFilter('the_content', [self::class, 'autoAppend'], 30);
            \Core\Hooks::addAction('theme-header', [self::class, 'headAssets']);
            \Core\Hooks::addAction('theme-footer', [self::class, 'footerAssets']);
        }

        // ---------------------------------------------------------------------
        // Early request handling (before the router renders anything)
        // ---------------------------------------------------------------------

        private static function handleEarlyRequests(): void
        {
            if (isset($_GET['mcmt_captcha_ajax'])) {
                self::captchaAjax();
            }

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['modo_comment_submit'])) {
                self::handleSubmission();
            }

            if (isset($_GET['modo_comment_action'], $_GET['cid'], $_GET['token'])) {
                self::handleModerationLink();
            }

            if (isset($_GET['modo_comment_unsubscribe'], $_GET['token'])) {
                self::handleUnsubscribe();
            }

            if (isset($_GET['modo_comment_report'], $_GET['token'])) {
                self::handleReport();
            }
        }

        private static function captchaAjax(): void
        {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, private');
            header('X-Content-Type-Options: nosniff');

            $ip = class_exists('\Core\Security') ? \Core\Security::clientIp() : '';
            if (class_exists('\Core\Security')
                && !\Core\Security::rateLimit('mcmt:captcha:' . hash('sha256', $ip), 30, 3600)) {
                http_response_code(429);
                echo json_encode(['ok' => false, 'error' => 'rate_limited'], JSON_UNESCAPED_SLASHES);
                exit;
            }

            $pageId = is_scalar($_GET['page_id'] ?? null) ? (int)$_GET['page_id'] : 0;
            if (ModoComments_Spam::mode() !== 'own') {
                echo json_encode(['ok' => false, 'error' => 'unavailable'], JSON_UNESCAPED_SLASHES);
                exit;
            }
            $data = ModoComments_Spam::renderOwnData($pageId);

            if (($data['style'] ?? '') !== 'image' || empty($data['image']) || empty($data['token'])) {
                echo json_encode(['ok' => false, 'error' => 'unavailable'], JSON_UNESCAPED_SLASHES);
                exit;
            }

            echo json_encode([
                'ok'     => true,
                'image'  => (string)$data['image'],
                'token'  => (string)$data['token'],
                'length' => (int)($data['length'] ?? 5),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        private static function handleSubmission(): void
        {
            $pageId = (int)($_POST['page_id'] ?? 0);
            $page = ModoComments_Repo::findPage($pageId);

            if (!$page) {
                self::flash('error', ModoComments::t('The page could not be found.'));
                self::redirect(ModoComments::absoluteUrl('/'));
            }

            if (!self::isPagePublic($page)) {
                self::flash('error', ModoComments::t('The page could not be found.'));
                self::redirect(ModoComments::absoluteUrl('/'));
            }

            $back = ModoComments::addQuery(ModoComments::pageUrl($page), []) . '#respond';

            if (!self::commentsEnabled($page, true) || !self::commentsOpen($page)) {
                self::flash('error', ModoComments::t('Comments are closed.'));
                self::redirect(ModoComments::pageUrl($page) . '#comments');
            }

            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($_POST['mf_csrf'] ?? '')) {
                self::fail($back, ModoComments::t('Security token expired. Please try again.'), [], self::oldInput());
            }

            // Honeypot: pretend success, never store anything.
            if (ModoComments::bool('honeypot') && trim((string)($_POST['modo_comment_hp'] ?? '')) !== '') {
                self::flash('success', ModoComments::t('Thank you for your comment.'));
                self::redirect(ModoComments::pageUrl($page) . '#comments');
            }

            $ts = (int)($_POST['modo_comment_ts'] ?? 0);
            $token = (string)($_POST['modo_comment_token'] ?? '');
            $minSeconds = max(0, ModoComments::int('min_seconds', 3));
            $age = time() - $ts;

            if ($ts <= 0 || $age > 86400
                || !ModoComments::verifyToken('submit', $pageId, $token, $ts)) {
                self::fail($back, ModoComments::t('Security token expired. Please try again.'), [], self::oldInput());
            }

            if ($age < $minSeconds) {
                self::fail($back, ModoComments::t('Please wait a few seconds before submitting.'), [], self::oldInput());
            }

            $ip = class_exists('\Core\Security') ? \Core\Security::clientIp() : '';
            $rateMax = max(1, ModoComments::int('rate_max', 5));
            $rateWindow = max(60, ModoComments::int('rate_window', 3600));

            if (class_exists('\Core\Security')
                && !\Core\Security::rateLimit('mcmt:ip:' . hash('sha256', $ip), $rateMax, $rateWindow)) {
                self::fail($back, ModoComments::t('You are commenting too fast. Please try again later.'), [], self::oldInput());
            }

            $captchaError = ModoComments_Spam::verify($pageId, $ts);
            if ($captchaError !== '') {
                self::fail($back, $captchaError, ['_form' => $captchaError], self::oldInput());
            }

            $user = ModoComments::currentUser();
            $name = $user ? (string)($user['username'] ?? '') : trim((string)($_POST['author_name'] ?? ''));
            $email = $user ? (string)($user['email'] ?? '') : trim((string)($_POST['author_email'] ?? ''));
            $url = ModoComments::bool('allow_website') ? trim((string)($_POST['author_url'] ?? '')) : '';

            $content = str_replace(["\r\n", "\r"], "\n", (string)($_POST['content'] ?? ''));
            $content = trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $content));
            $maxLength = max(10, ModoComments::int('max_length', 5000));
            $contentTooLong = mb_strlen($content) > $maxLength;
            $content = function_exists('mb_substr')
                ? mb_substr($content, 0, $maxLength)
                : substr($content, 0, $maxLength);

            $errors = [];
            $privacyRequired = ModoComments::bool('privacy_enabled');
            $privacyAccepted = !empty($_POST['privacy_accept']);

            if (!$user && ModoComments::bool('require_login')) {
                $errors['_form'] = ModoComments::t('You must be logged in to comment.');
            }

            if (!$user) {
                if ($name === '') {
                    $errors['author_name'] = ModoComments::t('Please enter your name.');
                } elseif (mb_strlen($name) > 80) {
                    $errors['author_name'] = ModoComments::t('The name is too long.');
                }

                if ($email === '' && ModoComments::bool('require_name_email')) {
                    $errors['author_email'] = ModoComments::t('Please enter your e-mail address.');
                } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $errors['author_email'] = ModoComments::t('Please enter a valid e-mail address.');
                }

                if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
                    $errors['author_url'] = ModoComments::t('Please enter a valid website URL.');
                } elseif ($url !== '' && !preg_match('#^https?://#i', $url)) {
                    $errors['author_url'] = ModoComments::t('Please enter a valid website URL.');
                }
            }

            $minLength = max(0, ModoComments::int('min_length', 2));
            if ($content === '') {
                $errors['content'] = ModoComments::t('Please write a comment.');
            } elseif ($contentTooLong) {
                $errors['content'] = ModoComments::t('The comment is too long.');
            } elseif (mb_strlen($content) < $minLength) {
                $errors['content'] = ModoComments::t('The comment is too short.');
            }

            if ($privacyRequired && !$privacyAccepted) {
                $errors['privacy'] = ModoComments::t('You must accept the Privacy Policy before commenting.');
            }

            if ($errors !== []) {
                self::fail($back, ModoComments::t('Please correct the highlighted fields.'), $errors, self::oldInput());
            }

            if (!ModoComments::bool('allow_replies')) {
                $parentId = 0;
            } else {
                $parentId = (int)($_POST['parent_id'] ?? 0);
            }

            $maxDepth = max(1, ModoComments::int('max_depth', 3));
            $parent = ModoComments_Repo::parentContext($pageId, $parentId, $maxDepth);
            if ($parent === null) {
                $parent = ['id' => 0, 'depth' => 0];
            }

            if ($email !== '' && ModoComments_Repo::duplicateExists($pageId, $email, $content)) {
                self::fail($back, ModoComments::t('Duplicate comment detected. You have already posted this comment.'), [], self::oldInput());
            }

            if ($email !== '' && class_exists('\Core\Security')
                && !\Core\Security::rateLimit('mcmt:email:' . hash('sha256', strtolower($email)), $rateMax, $rateWindow)) {
                self::fail($back, ModoComments::t('You are commenting too fast. Please try again later.'), [], self::oldInput());
            }

            $status = 'approved';
            if (ModoComments::bool('moderation')) {
                $status = 'pending';
            }
            if ($user && (ModoComments::bool('auto_approve_users') || ModoComments::isModerator())) {
                $status = 'approved';
            }

            $flags = ModoComments_Spam::contentFlags($name, $url, $content);
            if ($flags['spam']) {
                $status = 'spam';
            }

            $ipMode = ModoComments::opt('ip_mode', 'hash');
            $ipHash = '';
            $ipAddress = '';
            if ($ipMode === 'hash') {
                $ipHash = hash_hmac('sha256', $ip, ModoComments::secret());
            } elseif ($ipMode === 'full') {
                $ipAddress = $ip;
            }

            $commentId = ModoComments_Repo::create([
                'page_id'      => $pageId,
                'parent_id'    => (int)$parent['id'],
                'depth'        => (int)$parent['depth'],
                'user_id'      => $user ? (int)($user['id'] ?? 0) : 0,
                'author_name'  => $name !== '' ? $name : ModoComments::t('Guest'),
                'author_email' => $email,
                'author_url'   => $url,
                'content'      => $content,
                'status'       => $status,
                'notify'       => !empty($_POST['notify']),
                'ip_hash'      => $ipHash,
                'ip_address'   => $ipAddress,
                'user_agent'   => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 190),
                'spam_reason'  => $flags['reason'],
                'privacy_accepted' => $privacyAccepted,
                'privacy_version' => $privacyAccepted ? trim(ModoComments::opt('privacy_version')) : '',
                'approved_by'  => $status === 'approved' && $user ? (int)($user['id'] ?? 0) : null,
            ]);

            if ($commentId <= 0) {
                self::fail($back, ModoComments::t('The comment could not be saved. Please try again.'), [], self::oldInput());
            }

            if (!$user) {
                self::rememberCookie($name, $email, $url, !empty($_POST['remember']));
            }

            $comment = ModoComments_Repo::find($commentId) ?: [
                'id'           => $commentId,
                'page_id'      => $pageId,
                'author_name'  => $name,
                'author_email' => $email,
                'content'      => $content,
                'status'       => $status,
                'created_at'   => date('Y-m-d H:i:s'),
                'notify'       => !empty($_POST['notify']) ? 1 : 0,
            ];

            if (class_exists('\Core\Hooks')) {
                \Core\Hooks::doAction('modo_comments_after_submit', $commentId, $status);
            }

            if ($status === 'pending' || $status === 'approved') {
                ModoComments_Mail::adminNew($comment, $page);
            }

            if ($status === 'approved') {
                ModoComments_Mail::approved($comment, $page);

                if ((int)$parent['id'] > 0) {
                    $parentComment = ModoComments_Repo::find((int)$parent['id']);
                    if ($parentComment) {
                        ModoComments_Mail::reply($comment, $parentComment, $page);
                    }
                }
            }

            ModoComments::purgeCache();

            if ($status === 'pending') {
                self::flash('success', ModoComments::t('Thank you. Your comment is awaiting moderation.'));
                self::redirect(ModoComments::pageUrl($page) . '#comments');
            }

            if ($status === 'spam') {
                // Do not reveal spam classification to the sender.
                self::flash('success', ModoComments::t('Thank you for your comment.'));
                self::redirect(ModoComments::pageUrl($page) . '#comments');
            }

            self::flash('success', ModoComments::t('Thank you for your comment.'));
            self::redirect(ModoComments::pageUrl($page) . '#comment-' . $commentId);
        }

        private static function handleModerationLink(): void
        {
            $action = is_scalar($_GET['modo_comment_action'] ?? null) ? (string)$_GET['modo_comment_action'] : '';
            $id = is_scalar($_GET['cid'] ?? null) ? (int)$_GET['cid'] : 0;
            $expires = is_scalar($_GET['expires'] ?? null) ? (int)$_GET['expires'] : 0;
            $token = is_scalar($_GET['token'] ?? null) ? (string)$_GET['token'] : '';

            if (!in_array($action, ['approve', 'spam', 'trash'], true)
                || $expires < time()
                || !ModoComments::verifyToken('moderate:' . $action, $id, $token, $expires)) {
                self::flash('error', ModoComments::t('This moderation link is invalid or has expired.'));
                self::redirect(ModoComments::absoluteUrl('/'));
            }

            $comment = ModoComments_Repo::find($id);
            if (!$comment) {
                self::flash('error', ModoComments::t('The comment could not be found.'));
                self::redirect(ModoComments::absoluteUrl('/'));
            }

            $page = ModoComments_Repo::findPage((int)$comment['page_id']);
            if (!$page) {
                self::flash('error', ModoComments::t('The page could not be found.'));
                self::redirect(ModoComments::absoluteUrl('/'));
            }

            $status = $action === 'approve' ? 'approved' : ($action === 'spam' ? 'spam' : 'trash');
            ModoComments_Repo::setStatus($id, $status);

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('comment.link.' . $action, 'comment:' . $id);
            }

            if (class_exists('\Core\Hooks')) {
                \Core\Hooks::doAction('modo_comments_after_moderate', $id, $status);
            }

            if ($status === 'approved' && (string)($comment['status'] ?? '') !== 'approved') {
                $fresh = ModoComments_Repo::find($id);
                if ($fresh) {
                    ModoComments_Mail::approved($fresh, $page);
                    ModoComments_Mail::maybeReplyOnApproval($fresh, $page);
                }
            }

            ModoComments::purgeCache();

            $message = match ($action) {
                'approve' => ModoComments::t('Comment approved.'),
                'spam'    => ModoComments::t('Comment marked as spam.'),
                default   => ModoComments::t('Comment moved to trash.'),
            };

            self::flash('success', $message);
            self::redirect(ModoComments::pageUrl($page) . '#comments');
        }

        private static function handleUnsubscribe(): void
        {
            $id = is_scalar($_GET['modo_comment_unsubscribe'] ?? null) ? (int)$_GET['modo_comment_unsubscribe'] : 0;
            $token = is_scalar($_GET['token'] ?? null) ? (string)$_GET['token'] : '';

            if (!ModoComments::verifyToken('unsubscribe', $id, $token)) {
                self::flash('error', ModoComments::t('This unsubscribe link is invalid.'));
                self::redirect(ModoComments::absoluteUrl('/'));
            }

            $comment = ModoComments_Repo::find($id);
            if (!$comment) {
                self::flash('error', ModoComments::t('The comment could not be found.'));
                self::redirect(ModoComments::absoluteUrl('/'));
            }

            ModoComments_Repo::update($id, ['notify' => 0]);
            $page = ModoComments_Repo::findPage((int)$comment['page_id']);
            self::flash('success', ModoComments::t('You will no longer receive reply notifications.'));

            self::redirect($page ? ModoComments::pageUrl($page) . '#comment-' . $id : ModoComments::absoluteUrl('/'));
        }

        private static function handleReport(): void
        {
            $id = is_scalar($_GET['modo_comment_report'] ?? null) ? (int)$_GET['modo_comment_report'] : 0;
            $token = is_scalar($_GET['token'] ?? null) ? (string)$_GET['token'] : '';

            if (!ModoComments::verifyToken('report', $id, $token)) {
                self::flash('error', ModoComments::t('This report link is invalid.'));
                self::redirect(ModoComments::absoluteUrl('/'));
            }

            $comment = ModoComments_Repo::find($id);
            if (!$comment) {
                self::flash('error', ModoComments::t('The comment could not be found.'));
                self::redirect(ModoComments::absoluteUrl('/'));
            }

            $page = ModoComments_Repo::findPage((int)$comment['page_id']);
            if (!$page) {
                self::flash('error', ModoComments::t('The page could not be found.'));
                self::redirect(ModoComments::absoluteUrl('/'));
            }

            if (!empty($comment['reported'])) {
                self::flash('success', ModoComments::t('This comment has already been reported.'));
                self::redirect(ModoComments::pageUrl($page) . '#comment-' . $id);
            }

            $ip = class_exists('\Core\Security') ? \Core\Security::clientIp() : '';
            if (class_exists('\Core\Security') && !\Core\Security::rateLimit('mcmt:report:' . hash('sha256', $ip), 10, 3600)) {
                self::flash('error', ModoComments::t('You are reporting too many comments. Please try again later.'));
                self::redirect(ModoComments::pageUrl($page) . '#comment-' . $id);
            }

            ModoComments_Repo::update($id, ['reported' => 1]);
            ModoComments_Mail::report($comment, $page);

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('comment.report', 'comment:' . $id);
            }

            self::flash('success', ModoComments::t('Thank you for reporting this comment.'));
            self::redirect(ModoComments::pageUrl($page) . '#comment-' . $id);
        }

        // ---------------------------------------------------------------------
        // Content filters
        // ---------------------------------------------------------------------

        public static function shortcodes(string $content): string
        {
            if (defined('IN_ADMIN') && IN_ADMIN === true) {
                return $content;
            }

            if (!str_contains($content, '[modo_comments') && !str_contains($content, '[modo_recent_comments')) {
                return $content;
            }

            return (string)preg_replace_callback(
                '/\[(modo_comments|modo_recent_comments)\b([^\]]*)\]/i',
                static function (array $matches): string {
                    $tag = strtolower($matches[1]);
                    $attrs = (string)($matches[2] ?? '');

                    if ($tag === 'modo_recent_comments') {
                        $limit = 5;
                        if (preg_match('/limit\s*=\s*["\']?(\d+)["\']?/i', $attrs, $m)) {
                            $limit = max(1, min(50, (int)$m[1]));
                        }
                        return self::recentHtml($limit);
                    }

                    $pageId = null;
                    if (preg_match('/id\s*=\s*["\']?(\d+)["\']?/i', $attrs, $m)) {
                        $pageId = (int)$m[1];
                    }

                    return self::renderBlock($pageId, true);
                },
                $content
            ) ?? $content;
        }

        public static function autoAppend(string $content): string
        {
            if (defined('IN_ADMIN') && IN_ADMIN === true) {
                return $content;
            }
            if (self::$rendered) {
                return $content;
            }
            if (ModoComments::opt('auto_append', 'posts') === 'none') {
                return $content;
            }
            if (str_contains($content, '[modo_comments')) {
                return $content;
            }
            if (!class_exists('ThemeState') || !is_array(\ThemeState::$currentPage ?? null)) {
                return $content;
            }

            $page = \ThemeState::$currentPage;
            if (!self::isSingular($page) || !self::commentsEnabled($page, false)) {
                return $content;
            }

            self::$autoAppended = true;
            return $content . self::renderBlock((int)($page['id'] ?? 0), false);
        }

        private static function isSingular(array $page): bool
        {
            $pagePath = ModoComments::normalizePath(ModoComments::pageUrl($page));
            $requestPath = ModoComments::requestPath();
            return $pagePath === $requestPath;
        }

        // ---------------------------------------------------------------------
        // Rendering
        // ---------------------------------------------------------------------

        public static function renderBlock(?int $pageId = null, bool $explicit = false): string
        {
            if (defined('IN_ADMIN') && IN_ADMIN === true) {
                return '';
            }

            $page = $pageId !== null && $pageId > 0
                ? ModoComments_Repo::findPage($pageId)
                : (class_exists('ThemeState') ? (\ThemeState::$currentPage ?? null) : null);

            if (!is_array($page) || empty($page['id'])) {
                return '';
            }
            if (!self::isPagePublic($page) && !ModoComments::isModerator()) {
                return '';
            }
            if (!self::commentsEnabled($page, $explicit)) {
                return '';
            }

            $pageId = (int)$page['id'];
            $flash = self::takeFlash();
            $order = ModoComments::opt('order', 'asc') === 'desc' ? 'desc' : 'asc';
            $perPage = max(1, min(100, ModoComments::int('per_page', 20)));
            $maxDepth = max(1, ModoComments::int('max_depth', 3));

            $all = ModoComments_Repo::approvedForPage($pageId, $order);
            $byParent = [];
            foreach ($all as $comment) {
                $byParent[(int)$comment['parent_id']][] = $comment;
            }

            $roots = $byParent[0] ?? [];
            $totalRoots = count($roots);
            $pages = max(1, (int)ceil($totalRoots / $perPage));
            $rawPage = $_GET['modo_cpage'] ?? 1;
            $currentPage = is_scalar($rawPage) ? (int)$rawPage : 1;
            $currentPage = max(1, min($pages, $currentPage));
            $roots = array_slice($roots, ($currentPage - 1) * $perPage, $perPage);
            $tree = self::buildTree($roots, $byParent, 0);

            $user = ModoComments::currentUser();
            $open = self::commentsOpen($page);
            $requireLogin = ModoComments::bool('require_login');
            $canComment = $open && (!$requireLogin || $user !== null);

            $parentId = 0;
            $rawParent = $_GET['modo_reply'] ?? 0;
            if (is_scalar($rawParent)) {
                $parentId = (int)$rawParent;
            }
            $parent = null;
            if ($parentId > 0 && ModoComments::bool('allow_replies')) {
                $parent = ModoComments_Repo::parentContext($pageId, $parentId, $maxDepth);
                if ($parent === null) {
                    $parentId = 0;
                } else {
                    $parentId = (int)$parent['id'];
                }
            } else {
                $parentId = 0;
            }

            $cookie = self::readCookie();
            $old = is_array($flash['old'] ?? null) ? $flash['old'] : [];
            if (isset($old['parent_id'])) {
                $parentId = (int)$old['parent_id'];
            }

            $values = [
                'name'     => $user ? (string)($user['username'] ?? '') : (string)($old['name'] ?? $cookie['name'] ?? ''),
                'email'    => $user ? (string)($user['email'] ?? '') : (string)($old['email'] ?? $cookie['email'] ?? ''),
                'url'      => (string)($old['url'] ?? $cookie['url'] ?? ''),
                'content'  => (string)($old['content'] ?? ''),
                'notify'   => !empty($old['notify']) || (!isset($old['notify']) && !empty($cookie['notify'])),
                'remember' => !empty($old['remember']) || !empty($cookie['remember']),
                'privacy'  => !empty($old['privacy']),
            ];

            $ts = time();
            $baseUrl = ModoComments::addQuery(ModoComments::pageUrl($page), [
                'modo_cpage' => null,
                'modo_reply' => null,
            ]);

            $form = [
                'page_id'       => $pageId,
                'parent_id'     => $parentId,
                'csrf'          => ModoComments::csrf(),
                'ts'            => $ts,
                'token'         => ModoComments::token('submit', $pageId, $ts),
                'values'        => $values,
                'errors'        => is_array($flash['errors'] ?? null) ? $flash['errors'] : [],
                'open'          => $open,
                'can_comment'   => $canComment,
                'require_login' => $requireLogin,
                'user'          => $user,
                'max_length'    => max(10, ModoComments::int('max_length', 5000)),
                'allow_website' => ModoComments::bool('allow_website'),
                'allow_notify'  => ModoComments::bool('allow_notify'),
                'allow_remember'=> ModoComments::bool('allow_remember'),
                'require_name_email' => ModoComments::bool('require_name_email'),
                'privacy_enabled' => ModoComments::bool('privacy_enabled'),
                'privacy_url'     => ModoComments::opt('privacy_url'),
                'privacy_label'   => ModoComments::opt('privacy_label'),
                'captcha'       => $canComment && !$user ? ModoComments_Spam::render($pageId, $ts) : '',
                'parent'        => $parent && (int)($parent['id'] ?? 0) > 0 ? ModoComments_Repo::find((int)$parent['id']) : null,
                'max_depth'     => $maxDepth,
                'allow_replies' => ModoComments::bool('allow_replies'),
            ];

            $count = ModoComments_Repo::countApproved($pageId);
            $pagination = [
                'page'  => $currentPage,
                'pages' => $pages,
                'base'  => $baseUrl,
            ];

            $html = self::renderBlockHtml([
                'page'       => $page,
                'tree'       => $tree,
                'count'      => $count,
                'flash'      => $flash,
                'form'       => $form,
                'pagination' => $pagination,
                'open'       => $open,
            ]);

            self::$rendered = true;
            return $html;
        }

        /** @return array<int,array<string,mixed>> */
        private static function buildTree(array $items, array $byParent, int $level): array
        {
            if ($level > 10) {
                return [];
            }

            $out = [];
            foreach ($items as $item) {
                $id = (int)($item['id'] ?? 0);
                $children = $byParent[$id] ?? [];
                $item['children'] = $children !== [] ? self::buildTree($children, $byParent, $level + 1) : [];
                $out[] = $item;
            }
            return $out;
        }

        public static function commentsEnabled(array $page, bool $explicit = false): bool
        {
            if (!ModoComments::bool('enabled')) {
                return false;
            }

            $type = (string)($page['type'] ?? '');
            if (!in_array($type, ['post', 'page'], true)) {
                return false;
            }

            $meta = ModoComments_Repo::pageEnabled((int)($page['id'] ?? 0));
            if ($meta === '0') {
                return false;
            }
            if ($meta === '1') {
                return true;
            }

            if ($explicit) {
                return true;
            }

            $mode = ModoComments::opt('auto_append', 'posts');
            if ($mode === 'all') {
                return true;
            }

            return $mode === 'posts' && $type === 'post';
        }

        public static function commentsOpen(array $page): bool
        {
            if (!self::commentsEnabled($page, true)) {
                return false;
            }

            $days = max(0, ModoComments::int('close_after_days', 0));
            if ($days <= 0) {
                return true;
            }

            $raw = (string)($page['published_at'] ?? $page['created_at'] ?? '');
            $timestamp = $raw !== '' ? strtotime($raw) : false;
            if ($timestamp === false) {
                return true;
            }

            return time() < $timestamp + ($days * 86400);
        }

        public static function isPagePublic(array $page): bool
        {
            if ((string)($page['status'] ?? '') !== 'published') {
                return false;
            }

            $publishedAt = trim((string)($page['published_at'] ?? ''));
            if ($publishedAt !== '') {
                $timestamp = strtotime($publishedAt);
                if ($timestamp !== false && $timestamp > time()) {
                    return false;
                }
            }

            return true;
        }

        public static function headAssets(): void
        {
            if (self::$cssDone || (defined('IN_ADMIN') && IN_ADMIN === true)) {
                return;
            }
            if (!ModoComments::bool('enabled')) {
                return;
            }

            self::$cssDone = true;
            echo '<link rel="stylesheet" href="' . htmlspecialchars(ModoComments::assetUrl('modo-comments.css'), ENT_QUOTES, 'UTF-8') . '">' . PHP_EOL;
        }

        public static function footerAssets(): void
        {
            if (self::$jsDone || (defined('IN_ADMIN') && IN_ADMIN === true)) {
                return;
            }
            if (!self::$rendered && !self::$autoAppended) {
                return;
            }

            self::$jsDone = true;
            $strings = json_encode(ModoComments_I18n::jsStrings(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $maxLength = max(10, ModoComments::int('max_length', 5000));

            echo '<script>window.ModoCommentsL10n=' . $strings . ';window.ModoCommentsMaxLength=' . $maxLength . ';</script>' . PHP_EOL;
            echo '<script src="' . htmlspecialchars(ModoComments::assetUrl('modo-comments.js'), ENT_QUOTES, 'UTF-8') . '" defer></script>' . PHP_EOL;
        }

        public static function recentHtml(int $limit = 5): string
        {
            $items = ModoComments_Repo::recentApproved($limit);
            if ($items === []) {
                return '';
            }

            $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            $html = '<ul class="modo-comments-recent">';
            foreach ($items as $item) {
                $page = [
                    'id'        => (int)$item['page_id'],
                    'slug'      => (string)($item['page_slug'] ?? ''),
                    'type'      => (string)($item['page_type'] ?? 'post'),
                    'parent_id' => (int)($item['page_parent_id'] ?? 0),
                ];
                $url = ModoComments::pageUrl($page) . '#comment-' . (int)$item['id'];
                $html .= '<li class="modo-comments-recent__item">'
                    . '<a class="modo-comments-recent__link" href="' . $esc($url) . '">'
                    . $esc(self::excerpt((string)$item['content'], 90))
                    . '</a>'
                    . '<span class="modo-comments-recent__meta">' . $esc((string)$item['author_name']) . '</span>'
                    . '</li>';
            }
            $html .= '</ul>';

            return $html;
        }

        private static function excerpt(string $text, int $length): string
        {
            $text = trim((string)preg_replace('/\s+/u', ' ', strip_tags($text)));
            if (function_exists('mb_strlen') && mb_strlen($text) > $length) {
                return mb_substr($text, 0, $length) . '…';
            }
            return $text;
        }

        // ---------------------------------------------------------------------
        // Flash, cookies, redirects
        // ---------------------------------------------------------------------

        /** @param array<string,string> $errors @param array<string,mixed> $old */
        private static function flash(string $type, string $message, array $errors = [], array $old = []): void
        {
            $_SESSION['mcmt_flash'] = [
                'type'    => $type,
                'message' => $message,
                'errors'  => $errors,
                'old'     => $old,
            ];
        }

        /** @return array<string,mixed> */
        private static function takeFlash(): array
        {
            $flash = $_SESSION['mcmt_flash'] ?? [];
            unset($_SESSION['mcmt_flash']);
            return is_array($flash) ? $flash : [];
        }

        /** @return array<string,mixed> */
        private static function oldInput(): array
        {
            return [
                'name'      => trim((string)($_POST['author_name'] ?? '')),
                'email'     => trim((string)($_POST['author_email'] ?? '')),
                'url'       => trim((string)($_POST['author_url'] ?? '')),
                'content'   => trim((string)($_POST['content'] ?? '')),
                'notify'    => !empty($_POST['notify']),
                'remember'  => !empty($_POST['remember']),
                'privacy'   => !empty($_POST['privacy_accept']),
                'parent_id' => (int)($_POST['parent_id'] ?? 0),
            ];
        }

        /** @param array<string,string> $errors @param array<string,mixed> $old */
        private static function fail(string $url, string $message, array $errors = [], array $old = []): void
        {
            self::flash('error', $message, $errors, $old);
            self::redirect($url);
        }

        private static function redirect(string $url): void
        {
            if (!headers_sent()) {
                header('Location: ' . $url, true, 303);
            }
            exit;
        }

        /** @return array<string,string> */
        private static function readCookie(): array
        {
            if (empty($_COOKIE['modo_comments_author'])) {
                return [];
            }

            $raw = rawurldecode((string)$_COOKIE['modo_comments_author']);
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                return [];
            }

            return [
                'name'     => (string)($data['name'] ?? ''),
                'email'    => (string)($data['email'] ?? ''),
                'url'      => (string)($data['url'] ?? ''),
                'notify'   => !empty($data['notify']),
                'remember' => true,
            ];
        }

        private static function rememberCookie(string $name, string $email, string $url, bool $remember): void
        {
            if (!ModoComments::bool('allow_remember')) {
                return;
            }

            $base = class_exists('\Core\Router') ? rtrim((string)\Core\Router::getBaseSubdirectory(), '/') : '';
            $path = $base !== '' ? $base . '/' : '/';

            if (!$remember) {
                setcookie('modo_comments_author', '', [
                    'expires'  => time() - 3600,
                    'path'     => $path,
                    'httponly' => true,
                    'samesite' => 'Lax',
                    'secure'   => self::isHttps(),
                ]);
                return;
            }

            $payload = rawurlencode((string)json_encode([
                'name'   => $name,
                'email'  => $email,
                'url'    => $url,
                'notify' => !empty($_POST['notify']),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            setcookie('modo_comments_author', $payload, [
                'expires'  => time() + (30 * 86400),
                'path'     => $path,
                'httponly' => true,
                'samesite' => 'Lax',
                'secure'   => self::isHttps(),
            ]);
        }

        private static function isHttps(): bool
        {
            if (class_exists('\Core\Config') && method_exists('\Core\Config', 'requestIsHttps')) {
                try {
                    return (bool)\Core\Config::requestIsHttps();
                } catch (\Throwable $e) {
                    // fall through
                }
            }

            return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        }

        private static function renderBlockHtml(array $vars): string
        {
            extract($vars, EXTR_SKIP);
        /** @var array<string,mixed> $page */
        /** @var array<int,array<string,mixed>> $tree */
        /** @var int $count */
        /** @var array<string,mixed> $flash */
        /** @var array<string,mixed> $form */
        /** @var array<string,mixed> $pagination */
        /** @var bool $open */

        $t = static fn(string $key, array $args = []): string => ModoComments_I18n::t($key, $args);
        $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

        $renderComment = static function (array $comment, int $level) use (&$renderComment, $t, $esc, $form, $page): void {
            $id = (int)$comment['id'];
            $name = (string)$comment['author_name'];
            $email = (string)($comment['author_email'] ?? '');
            $url = trim((string)($comment['author_url'] ?? ''));
            $timestamp = strtotime((string)($comment['created_at'] ?? '')) ?: time();
            $date = date('d.m.Y H:i', $timestamp);
            $iso = date('c', $timestamp);
            $avatarUrl = '';

            if (ModoComments::bool('gravatar') && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $avatarUrl = 'https://www.gravatar.com/avatar/' . md5(strtolower(trim($email))) . '?s=72&d=mp&r=g';
            }

            $initials = '';
            foreach (preg_split('/\s+/u', trim($name)) ?: [] as $part) {
                if ($part !== '') {
                    $initials .= mb_substr($part, 0, 1);
                    if (mb_strlen($initials) >= 2) {
                        break;
                    }
                }
            }
            $initials = $initials !== '' ? mb_strtoupper($initials) : '?';
            $hue = (int)(abs(crc32($name)) % 360);

            $replyUrl = ModoComments::addQuery(ModoComments::pageUrl($page), ['modo_reply' => $id]) . '#respond';
            $reportUrl = ModoComments::reportUrl($page, $id);
            $canReply = !empty($form['allow_replies']) && $level < (int)($form['max_depth'] ?? 3);

            echo '<li id="comment-' . $id . '" class="modo-comments__item modo-comments__item--level-' . $level . '">';
            echo '<article class="modo-comments__body">';

            echo '<div class="modo-comments__avatar" aria-hidden="true">';
            if ($avatarUrl !== '') {
                echo '<img src="' . $esc($avatarUrl) . '" alt="" width="36" height="36" loading="lazy" decoding="async">';
            } else {
                echo '<span style="background:hsl(' . $hue . ',48%,42%)">' . $esc($initials) . '</span>';
            }
            echo '</div>';

            echo '<div class="modo-comments__main">';
            echo '<header class="modo-comments__meta">';
            if ($url !== '' && filter_var($url, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $url)) {
                echo '<a class="modo-comments__author" href="' . $esc($url) . '" rel="nofollow ugc noopener noreferrer" target="_blank">' . $esc($name) . '</a>';
            } else {
                echo '<span class="modo-comments__author">' . $esc($name) . '</span>';
            }
            echo '<time class="modo-comments__date" datetime="' . $esc($iso) . '">' . $esc($date) . '</time>';
            echo '<a class="modo-comments__permalink" href="#comment-' . $id . '" aria-label="' . $esc($t('Permalink')) . '">#</a>';
            echo '</header>';

            $contentHtml = nl2br($esc((string)$comment['content']));
            if (class_exists('\Core\Hooks')) {
                $filtered = \Core\Hooks::applyFilters('modo_comments_content_html', $contentHtml, $comment);
                if (is_string($filtered)) {
                    $contentHtml = $filtered;
                }
            }

            echo '<div class="modo-comments__content">' . $contentHtml . '</div>';

            echo '<footer class="modo-comments__actions">';
            if ($canReply) {
                echo '<a class="modo-comments__reply" href="' . $esc($replyUrl) . '" data-modo-reply-to="' . $id . '" data-modo-reply-name="' . $esc($name) . '">' . $esc($t('Reply')) . '</a>';
            }
            echo '<a class="modo-comments__report" href="' . $esc($reportUrl) . '" data-modo-confirm="' . $esc($t('Report this comment?')) . '">' . $esc($t('Report')) . '</a>';
            echo '</footer>';

            echo '</div></article>';

            if (!empty($comment['children']) && is_array($comment['children'])) {
                echo '<ol class="modo-comments__children">';
                foreach ($comment['children'] as $child) {
                    $renderComment($child, $level + 1);
                }
                echo '</ol>';
            }

            echo '</li>';
        };

            ob_start();
            ?>


<section id="comments" class="modo-comments">
    <header class="modo-comments__header">
        <h2 class="modo-comments__title">
            <?= $esc($t('Comments')) ?>
            <span class="modo-comments__count"><?= $esc(ModoComments_I18n::countLabel((int)$count)) ?></span>
        </h2>
    </header>

    <?php if (!empty($flash['message'])): ?>
        <div class="modo-comments__flash modo-comments__flash--<?= $esc((string)($flash['type'] ?? 'info')) ?>" role="status">
            <?= $esc((string)$flash['message']) ?>
        </div>
    <?php endif; ?>

    <?php if ($tree === []): ?>
        <p class="modo-comments__empty"><?= $esc($t('No comments yet. Be the first to comment.')) ?></p>
    <?php else: ?>
        <ol class="modo-comments__list">
            <?php foreach ($tree as $comment) { $renderComment($comment, 0); } ?>
        </ol>

        <?php if ((int)$pagination['pages'] > 1): ?>
            <nav class="modo-comments__pagination" aria-label="<?= $esc($t('Comments pagination')) ?>">
                <?php
                $current = (int)$pagination['page'];
                $pages = (int)$pagination['pages'];
                $link = static function (int $number) use ($pagination): string {
                    return ModoComments::addQuery((string)$pagination['base'], ['modo_cpage' => $number]) . '#comments';
                };

                if ($current > 1): ?>
                    <a class="modo-comments__page modo-comments__page--prev" href="<?= $esc($link($current - 1)) ?>">&larr; <?= $esc($t('Newer comments')) ?></a>
                <?php endif;

                for ($i = 1; $i <= $pages; $i++):
                    if ($pages > 9 && $i > 2 && $i < $pages - 1 && abs($i - $current) > 2) {
                        if ($i === 3 || $i === $pages - 2) {
                            echo '<span class="modo-comments__page-gap">…</span>';
                        }
                        continue;
                    }
                    ?>
                    <a class="modo-comments__page<?= $i === $current ? ' is-current' : '' ?>" href="<?= $esc($link($i)) ?>"<?= $i === $current ? ' aria-current="page"' : '' ?>><?= $i ?></a>
                <?php endfor;

                if ($current < $pages): ?>
                    <a class="modo-comments__page modo-comments__page--next" href="<?= $esc($link($current + 1)) ?>"><?= $esc($t('Older comments')) ?> &rarr;</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>

    <div id="respond" class="modo-comments__respond">
        <?php if (!$open): ?>
            <p class="modo-comments__closed"><?= $esc($t('Comments are closed.')) ?></p>
        <?php elseif (!empty($form['require_login']) && empty($form['user'])): ?>
            <p class="modo-comments__login">
                <?= $esc($t('You must be logged in to comment.')) ?>
                <a href="<?= $esc(ModoComments::adminUrl('login.php')) ?>"><?= $esc($t('Log in')) ?></a>
            </p>
        <?php elseif (!empty($form['can_comment'])): ?>
            <?php if (!empty($form['parent'])): ?>
                <div class="modo-comments__replying">
                    <?= $esc(sprintf($t('Replying to %s'), (string)$form['parent']['author_name'])) ?>
                    <a href="<?= $esc(ModoComments::pageUrl($page)) ?>#respond" data-modo-cancel-reply><?= $esc($t('Cancel')) ?></a>
                </div>
            <?php endif; ?>

            <form id="modo-comment-form" class="modo-comments__form" method="post" action="#respond">
                <input type="hidden" name="modo_comment_submit" value="1">
                <input type="hidden" name="page_id" value="<?= (int)$form['page_id'] ?>">
                <input type="hidden" name="parent_id" value="<?= (int)$form['parent_id'] ?>" data-modo-parent-input>
                <input type="hidden" name="mf_csrf" value="<?= $esc((string)$form['csrf']) ?>">
                <input type="hidden" name="modo_comment_ts" value="<?= (int)$form['ts'] ?>">
                <input type="hidden" name="modo_comment_token" value="<?= $esc((string)$form['token']) ?>">

                <div class="modo-comments__hp" aria-hidden="true">
                    <label>Leave this field empty</label>
                    <input type="text" name="modo_comment_hp" value="" tabindex="-1" autocomplete="off">
                </div>

                <?php if (!empty($form['errors']['_form'])): ?>
                    <div class="modo-comments__error modo-comments__error--form"><?= $esc((string)$form['errors']['_form']) ?></div>
                <?php endif; ?>

                <?php if (empty($form['user'])): ?>
                    <div class="modo-comments__row">
                        <div class="modo-comments__field">
                            <label class="modo-comments__label" for="modo-comment-name"><?= $esc($t('Name')) ?> <span class="modo-comments__req">*</span></label>
                            <input class="modo-comments__input<?= isset($form['errors']['author_name']) ? ' is-invalid' : '' ?>" id="modo-comment-name" type="text" name="author_name" value="<?= $esc((string)$form['values']['name']) ?>" maxlength="80" required autocomplete="name">
                            <?php if (isset($form['errors']['author_name'])): ?><div class="modo-comments__error"><?= $esc((string)$form['errors']['author_name']) ?></div><?php endif; ?>
                        </div>
                        <div class="modo-comments__field">
                            <label class="modo-comments__label" for="modo-comment-email"><?= $esc($t('E-mail')) ?> <?php if (!empty($form['require_name_email'])): ?><span class="modo-comments__req">*</span><?php endif; ?></label>
                            <input class="modo-comments__input<?= isset($form['errors']['author_email']) ? ' is-invalid' : '' ?>" id="modo-comment-email" type="email" name="author_email" value="<?= $esc((string)$form['values']['email']) ?>"<?= !empty($form['require_name_email']) ? ' required' : '' ?> autocomplete="email">
                            <div class="modo-comments__hint"><?= $esc($t('Your e-mail address will not be published.')) ?></div>
                            <?php if (isset($form['errors']['author_email'])): ?><div class="modo-comments__error"><?= $esc((string)$form['errors']['author_email']) ?></div><?php endif; ?>
                        </div>
                    </div>

                    <?php if (!empty($form['allow_website'])): ?>
                        <div class="modo-comments__field">
                            <label class="modo-comments__label" for="modo-comment-url"><?= $esc($t('Website')) ?></label>
                            <input class="modo-comments__input<?= isset($form['errors']['author_url']) ? ' is-invalid' : '' ?>" id="modo-comment-url" type="url" name="author_url" value="<?= $esc((string)$form['values']['url']) ?>" placeholder="https://" autocomplete="url">
                            <?php if (isset($form['errors']['author_url'])): ?><div class="modo-comments__error"><?= $esc((string)$form['errors']['author_url']) ?></div><?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="modo-comments__signed-in">
                        <?= $esc(sprintf($t('You are commenting as %s.'), (string)$form['user']['username'])) ?>
                    </p>
                <?php endif; ?>

                <div class="modo-comments__field">
                    <label class="modo-comments__label" for="modo-comment-content"><?= $esc($t('Comment')) ?> <span class="modo-comments__req">*</span></label>
                    <textarea class="modo-comments__input modo-comments__textarea<?= isset($form['errors']['content']) ? ' is-invalid' : '' ?>" id="modo-comment-content" name="content" rows="5" maxlength="<?= (int)$form['max_length'] ?>" required data-modo-counter><?= $esc((string)$form['values']['content']) ?></textarea>
                    <div class="modo-comments__counter"><span data-modo-counter-value><?= (int)mb_strlen((string)$form['values']['content']) ?></span> / <?= (int)$form['max_length'] ?></div>
                    <?php if (isset($form['errors']['content'])): ?><div class="modo-comments__error"><?= $esc((string)$form['errors']['content']) ?></div><?php endif; ?>
                </div>

                <?php if (!empty($form['allow_notify'])): ?>
                    <label class="modo-comments__check">
                        <input type="checkbox" name="notify" value="1"<?= !empty($form['values']['notify']) ? ' checked' : '' ?>>
                        <span><?= $esc($t('Notify me of follow-up comments')) ?></span>
                    </label>
                <?php endif; ?>

                <?php if (empty($form['user']) && !empty($form['allow_remember'])): ?>
                    <label class="modo-comments__check">
                        <input type="checkbox" name="remember" value="1"<?= !empty($form['values']['remember']) ? ' checked' : '' ?>>
                        <span><?= $esc($t('Remember my details')) ?></span>
                    </label>
                <?php endif; ?>

                <?php if (!empty($form['privacy_enabled'])): ?>
                    <?php
                    $privacyTemplate = trim((string)($form['privacy_label'] ?? ''));
                    if ($privacyTemplate === '') {
                        $privacyTemplate = $t('I have read the {policy} and accept the processing of my data for the purpose of publishing this comment.');
                    }

                    $privacyLink = $t('Privacy Policy');
                    if (trim((string)($form['privacy_url'] ?? '')) !== '') {
                        $privacyLink = '<a href="' . $esc((string)$form['privacy_url']) . '" target="_blank" rel="noopener noreferrer">' . $esc($t('Privacy Policy')) . '</a>';
                    }

                    $privacyLabelHtml = str_replace('{policy}', $privacyLink, $esc($privacyTemplate));
                    if (!str_contains($privacyTemplate, '{policy}')) {
                        $privacyLabelHtml .= ' ' . $privacyLink;
                    }
                    ?>
                    <label class="modo-comments__check modo-comments__check--privacy">
                        <input type="checkbox" name="privacy_accept" value="1" required<?= !empty($form['values']['privacy']) ? ' checked' : '' ?>>
                        <span><?= $privacyLabelHtml ?></span>
                    </label>
                    <?php if (isset($form['errors']['privacy'])): ?>
                        <div class="modo-comments__error"><?= $esc((string)$form['errors']['privacy']) ?></div>
                    <?php endif; ?>
                <?php endif; ?>

                <?= $form['captcha'] ?>

                <div class="modo-comments__submit-row">
                    <button class="modo-comments__submit" type="submit"><?= $esc($t('Publish comment')) ?></button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</section>

<?php
            return (string)ob_get_clean();
        }
    }
}

if (!function_exists('modo_comments')) {
    function modo_comments(?int $pageId = null, bool $echo = true): string
    {
        $html = ModoComments_Frontend::renderBlock($pageId, true);
        if ($echo) {
            echo $html;
        }
        return $html;
    }
}

if (!function_exists('the_comments')) {
    function the_comments(?int $pageId = null): void
    {
        modo_comments($pageId, true);
    }
}

if (!function_exists('modo_comments_count')) {
    function modo_comments_count(?int $pageId = null): int
    {
        $pageId = $pageId ?? (int)(class_exists('ThemeState') ? (\ThemeState::$currentPage['id'] ?? 0) : 0);
        return ModoComments_Repo::countApproved((int)$pageId);
    }
}

if (!function_exists('modo_comments_open')) {
    function modo_comments_open(?int $pageId = null): bool
    {
        $page = $pageId !== null
            ? ModoComments_Repo::findPage((int)$pageId)
            : (class_exists('ThemeState') ? (\ThemeState::$currentPage ?? null) : null);

        return is_array($page) ? ModoComments_Frontend::commentsOpen($page) : false;
    }
}

if (!function_exists('modo_recent_comments')) {
    function modo_recent_comments(int $limit = 5, bool $echo = true): string
    {
        $html = ModoComments_Frontend::recentHtml($limit);
        if ($echo) {
            echo $html;
        }
        return $html;
    }
}

/**
 * Admin screens, moderation actions, dashboard widget and editor panel.
 */
if (!class_exists('ModoComments_Admin')) {

    final class ModoComments_Admin
    {
        private const STATUSES = ['pending', 'approved', 'spam', 'trash'];

        public static function init(): void
        {
            self::handleActions();

            \Core\Hooks::addAction('admin_head', [self::class, 'headAssets']);
            \Core\Hooks::addAction('admin_footer', [self::class, 'footerAssets']);
            \Core\Hooks::addAction('admin_dashboard_widgets', [self::class, 'dashboardWidget']);
        }

        // ---------------------------------------------------------------------
        // Actions
        // ---------------------------------------------------------------------

        private static function handleActions(): void
        {
            if (!class_exists('\Core\Auth') || !\Core\Auth::check()) {
                return;
            }

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['modo_comments_panel'])) {
                self::handlePageToggle();
            }

            if (isset($_REQUEST['mcmt_action'], $_REQUEST['cid'])
                && is_scalar($_REQUEST['mcmt_action'])
                && is_scalar($_REQUEST['cid'])) {
                self::handleSingleAction();
            }

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                if (isset($_GET['mcmt_export'], $_GET['csrf'])) {
                    self::handleExport();
                }
                if (isset($_GET['mcmt_empty'], $_GET['csrf'])) {
                    self::handleEmpty();
                }
                return;
            }

            if (isset($_POST['mcmt_bulk'])) {
                self::handleBulk();
            }
            if (isset($_POST['mcmt_save_comment'])) {
                self::handleSaveComment();
            }
            if (isset($_POST['mcmt_reply'])) {
                self::handleReply();
            }
            if (isset($_POST['mcmt_settings'])) {
                self::handleSettingsSave();
            }
            if (isset($_POST['mcmt_privacy_delete'])) {
                self::handlePrivacyDelete();
            }
            if (isset($_POST['mcmt_purge_data'])) {
                self::handlePurgeData();
            }
            if (isset($_POST['mcmt_cleanup'])) {
                self::handleCleanup();
            }
            if (isset($_POST['mcmt_test_mail'])) {
                self::handleTestMail();
            }
        }

        private static function handleSingleAction(): void
        {
            if (!ModoComments::isModerator()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'capability');
            }

            $action = (string)$_REQUEST['mcmt_action'];
            $id = (int)$_REQUEST['cid'];
            $csrf = (string)($_REQUEST['csrf'] ?? $_REQUEST['mcmt_csrf'] ?? '');

            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($csrf)) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'csrf');
            }

            $comment = ModoComments_Repo::find($id);
            if (!$comment) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'notfound');
            }

            $message = 'updated';
            $hookStatus = 'deleted';

            if ($action === 'delete') {
                ModoComments_Repo::delete($id);
                $message = 'deleted';
            } else {
                $statusMap = [
                    'approve' => 'approved',
                    'pending' => 'pending',
                    'spam'    => 'spam',
                    'trash'   => 'trash',
                    'restore' => 'pending',
                ];
                if (!isset($statusMap[$action])) {
                    self::redirectBack('plugins.php?id=' . ModoComments::ID, 'invalid');
                }

                $status = $statusMap[$action];
                $hookStatus = $status;
                $previousStatus = (string)($comment['status'] ?? '');
                ModoComments_Repo::setStatus($id, $status, (int)\Core\Auth::id());

                if ($status === 'approved' && $previousStatus !== 'approved') {
                    $fresh = ModoComments_Repo::find($id);
                    $page = $fresh ? ModoComments_Repo::findPage((int)$fresh['page_id']) : null;
                    if ($fresh && $page) {
                        ModoComments_Mail::approved($fresh, $page);
                        ModoComments_Mail::maybeReplyOnApproval($fresh, $page);
                    }
                }

                $message = match ($action) {
                    'approve' => 'approved',
                    'spam'    => 'spam',
                    'trash'   => 'trash',
                    'restore' => 'restored',
                    default   => 'pending',
                };
            }

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('comment.admin.' . $action, 'comment:' . $id);
            }

            if (class_exists('\Core\Hooks')) {
                \Core\Hooks::doAction('modo_comments_after_moderate', $id, $hookStatus);
            }

            ModoComments::purgeCache();
            self::redirectBack('plugins.php?id=' . ModoComments::ID, $message);
        }

        private static function handleBulk(): void
        {
            if (!ModoComments::isModerator()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'capability');
            }

            $csrf = (string)($_POST['mcmt_csrf'] ?? '');
            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($csrf)) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'csrf');
            }

            $action = (string)($_POST['mcmt_bulk_action'] ?? '');
            $ids = $_POST['ids'] ?? [];
            if (!is_array($ids) || $ids === []) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'invalid');
            }

            $ids = array_map('intval', $ids);
            $count = 0;

            if ($action === 'delete') {
                $count = ModoComments_Repo::deleteMany($ids);
            } else {
                $statusMap = [
                    'approve' => 'approved',
                    'pending' => 'pending',
                    'spam'    => 'spam',
                    'trash'   => 'trash',
                    'restore' => 'pending',
                ];
                if (!isset($statusMap[$action])) {
                    self::redirectBack('plugins.php?id=' . ModoComments::ID, 'invalid');
                }
                $status = $statusMap[$action];
                $count = ModoComments_Repo::bulkStatus($ids, $status, (int)\Core\Auth::id());

                if ($status === 'approved') {
                    foreach ($ids as $commentId) {
                        $comment = ModoComments_Repo::find((int)$commentId);
                        $page = $comment ? ModoComments_Repo::findPage((int)$comment['page_id']) : null;
                        if ($comment && $page) {
                            ModoComments_Mail::approved($comment, $page);
                            ModoComments_Mail::maybeReplyOnApproval($comment, $page);
                        }
                    }
                }
            }

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('comment.bulk.' . $action, 'comments:' . $count);
            }

            if (class_exists('\Core\Hooks')) {
                $hookStatus = $action === 'delete' ? 'deleted' : ($statusMap[$action] ?? 'pending');
                foreach ($ids as $commentId) {
                    \Core\Hooks::doAction('modo_comments_after_moderate', (int)$commentId, $hookStatus);
                }
            }

            ModoComments::purgeCache();
            self::redirectBack('plugins.php?id=' . ModoComments::ID, 'bulk', (string)$count);
        }

        private static function handleSaveComment(): void
        {
            if (!ModoComments::isModerator()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'capability');
            }

            $csrf = (string)($_POST['mcmt_csrf'] ?? '');
            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($csrf)) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'csrf');
            }

            $id = (int)($_POST['cid'] ?? 0);
            $comment = ModoComments_Repo::find($id);
            if (!$comment) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'notfound');
            }

            $name = trim((string)($_POST['author_name'] ?? ''));
            $email = trim((string)($_POST['author_email'] ?? ''));
            $url = trim((string)($_POST['author_url'] ?? ''));
            $content = trim((string)($_POST['content'] ?? ''));
            $status = (string)($_POST['status'] ?? 'pending');

            if ($name === '') {
                $name = ModoComments::t('Guest');
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $email = '';
            }
            if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url))) {
                $url = '';
            }
            if ($content === '') {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=edit&cid=' . $id, 'invalid');
            }
            if (!in_array($status, self::STATUSES, true)) {
                $status = 'pending';
            }

            ModoComments_Repo::update($id, [
                'author_name'  => $name,
                'author_email' => $email,
                'author_url'   => $url,
                'content'      => $content,
                'status'       => $status,
                'notify'       => !empty($_POST['notify']),
            ], (int)\Core\Auth::id());

            if ($status === 'approved' && (string)($comment['status'] ?? '') !== 'approved') {
                $fresh = ModoComments_Repo::find($id);
                $page = $fresh ? ModoComments_Repo::findPage((int)$fresh['page_id']) : null;
                if ($fresh && $page) {
                    ModoComments_Mail::approved($fresh, $page);
                    ModoComments_Mail::maybeReplyOnApproval($fresh, $page);
                }
            }

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('comment.admin.edit', 'comment:' . $id);
            }

            ModoComments::purgeCache();
            self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=edit&cid=' . $id, 'saved');
        }

        private static function handleReply(): void
        {
            if (!ModoComments::isModerator()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'capability');
            }

            $csrf = (string)($_POST['mcmt_csrf'] ?? '');
            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($csrf)) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'csrf');
            }

            $parentId = (int)($_POST['parent_id'] ?? 0);
            $parent = ModoComments_Repo::find($parentId);
            if (!$parent) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'notfound');
            }

            $page = ModoComments_Repo::findPage((int)$parent['page_id']);
            if (!$page) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'notfound');
            }

            $content = trim((string)($_POST['content'] ?? ''));
            if ($content === '') {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=reply&cid=' . $parentId, 'invalid');
            }

            $user = ModoComments::currentUser();
            $maxDepth = max(1, ModoComments::int('max_depth', 3));
            $context = ModoComments_Repo::parentContext((int)$parent['page_id'], $parentId, $maxDepth);
            if ($context === null) {
                $context = ['id' => 0, 'depth' => 0];
            }

            $id = ModoComments_Repo::create([
                'page_id'      => (int)$parent['page_id'],
                'parent_id'    => (int)$context['id'],
                'depth'        => (int)$context['depth'],
                'user_id'      => $user ? (int)($user['id'] ?? 0) : 0,
                'author_name'  => $user ? (string)($user['username'] ?? '') : ModoComments::t('Moderator'),
                'author_email' => $user ? (string)($user['email'] ?? '') : '',
                'author_url'   => '',
                'content'      => $content,
                'status'       => 'approved',
                'notify'       => !empty($_POST['notify_parent']),
                'approved_by'  => $user ? (int)($user['id'] ?? 0) : null,
            ]);

            if ($id <= 0) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'invalid');
            }

            $comment = ModoComments_Repo::find($id);
            if ($comment && !empty($_POST['notify_parent'])) {
                $parent['notify'] = 1;
                ModoComments_Mail::reply($comment, $parent, $page);
            }

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('comment.admin.reply', 'comment:' . $id);
            }

            ModoComments::purgeCache();
            self::redirectBack('plugins.php?id=' . ModoComments::ID, 'replied');
        }

        private static function handleSettingsSave(): void
        {
            if (!ModoComments::isAdminUser()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'capability');
            }

            $csrf = (string)($_POST['mcmt_csrf'] ?? '');
            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($csrf)) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'csrf');
            }

            self::saveSettings($_POST);
            ModoComments::purgeCache();
            self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'settings');
        }

        private static function handlePrivacyDelete(): void
        {
            if (!ModoComments::isAdminUser()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'capability');
            }

            $csrf = (string)($_POST['mcmt_csrf'] ?? '');
            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($csrf)) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'csrf');
            }

            $email = trim(is_scalar($_POST['email'] ?? null) ? (string)$_POST['email'] : '');
            $count = ModoComments_Repo::deleteByEmail($email);

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('comment.admin.privacy_delete', 'email-hash:' . hash('sha256', strtolower($email)));
            }

            ModoComments::purgeCache();
            self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'privacy_deleted', (string)$count);
        }

        private static function handlePurgeData(): void
        {
            if (!ModoComments::isAdminUser()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'capability');
            }

            $csrf = (string)($_POST['mcmt_csrf'] ?? '');
            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($csrf)) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'csrf');
            }

            if (empty($_POST['confirm'])) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'invalid');
            }

            ModoComments_Repo::purgeAll();
            ModoComments::deleteAllSettings();

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('comment.admin.purge', 'plugin:modo-comments');
            }

            ModoComments::purgeCache();
            self::redirectBack('plugins.php?id=' . ModoComments::ID, 'purged');
        }

        private static function handleCleanup(): void
        {
            if (!ModoComments::isAdminUser()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'capability');
            }

            $csrf = (string)($_POST['mcmt_csrf'] ?? '');
            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($csrf)) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'csrf');
            }

            $removed = ModoComments_Repo::cleanup(ModoComments::int('retention_days', 90));
            ModoComments::setOption('last_cleanup', date('Y-m-d H:i:s'));
            ModoComments::purgeCache();

            self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'cleanup', (string)$removed);
        }

        private static function handleTestMail(): void
        {
            if (!ModoComments::isAdminUser()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'capability');
            }

            $csrf = (string)($_POST['mcmt_csrf'] ?? '');
            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($csrf)) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings', 'csrf');
            }

            $to = trim(is_scalar($_POST['email'] ?? null) ? (string)$_POST['email'] : '');
            if ($to === '') {
                $to = ModoComments::adminEmail();
            }

            $ok = $to !== '' && ModoComments_Mail::sendTest($to);
            $detail = '';
            if (!$ok && class_exists('\Core\Mailer') && \Core\Mailer::lastError() !== '') {
                $detail = (string)\Core\Mailer::lastError();
            }

            self::redirectBack(
                'plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings',
                $ok ? 'test_ok' : 'test_err',
                $detail
            );
        }

        private static function handleExport(): void
        {
            if (!ModoComments::isModerator()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'capability');
            }

            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken(is_scalar($_GET['csrf'] ?? null) ? (string)$_GET['csrf'] : '')) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'csrf');
            }

            self::exportCsv();
        }

        private static function handleEmpty(): void
        {
            if (!ModoComments::isModerator()) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'capability');
            }

            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken(is_scalar($_GET['csrf'] ?? null) ? (string)$_GET['csrf'] : '')) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'csrf');
            }

            $status = self::getString('mcmt_empty');
            if (!in_array($status, ['spam', 'trash'], true)) {
                self::redirectBack('plugins.php?id=' . ModoComments::ID, 'invalid');
            }

            $count = ModoComments_Repo::deleteByStatus($status);
            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('comment.admin.empty', 'status:' . $status);
            }

            ModoComments::purgeCache();
            self::redirectBack('plugins.php?id=' . ModoComments::ID . '&mcmt_view=' . $status, 'bulk', (string)$count);
        }

        // ---------------------------------------------------------------------
        // Settings saving
        // ---------------------------------------------------------------------

        private static function saveSettings(array $post): void
        {
            $textKeys = [
                'notify_email', 'from_email', 'blocked_words',
                'privacy_url', 'privacy_label', 'privacy_version',
                'hcaptcha_site', 'hcaptcha_secret',
                'recaptcha_site', 'recaptcha_secret',
                'turnstile_site', 'turnstile_secret',
            ];
            foreach ($textKeys as $key) {
                if (!array_key_exists('mcmt_' . $key, $post)) {
                    continue;
                }

                $value = (string)$post['mcmt_' . $key];
                if ($key === 'notify_email' || $key === 'from_email') {
                    $value = trim($value);
                    if ($value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                        $value = '';
                    }
                } elseif ($key === 'blocked_words') {
                    $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
                } elseif ($key === 'privacy_url') {
                    $value = trim($value);
                    if ($value !== ''
                        && !filter_var($value, FILTER_VALIDATE_URL)
                        && !str_starts_with($value, '/')
                        && !str_starts_with($value, '#')) {
                        $value = '';
                    }
                } else {
                    $value = trim($value);
                }

                ModoComments::setOption($key, $value);
            }

            $boolKeys = [
                'enabled', 'allow_website', 'allow_notify', 'allow_replies', 'allow_remember',
                'moderation', 'auto_approve_users', 'notify_admin', 'notify_commenter',
                'notify_parent', 'reply_to_commenter', 'honeypot', 'gravatar',
                'require_login', 'require_name_email', 'privacy_enabled',
            ];
            foreach ($boolKeys as $key) {
                ModoComments::setOption($key, isset($post['mcmt_' . $key]) ? '1' : '0');
            }

            $intKeys = [
                'close_after_days' => [0, 3650],
                'max_depth'        => [1, 10],
                'per_page'         => [1, 100],
                'max_length'       => [10, 20000],
                'min_length'       => [0, 1000],
                'moderate_links'   => [0, 100],
                'min_seconds'      => [0, 60],
                'rate_max'         => [1, 1000],
                'rate_window'      => [60, 86400],
                'retention_days'   => [1, 3650],
                'own_length'       => [4, 6],
                'own_ttl'          => [60, 3600],
            ];
            foreach ($intKeys as $key => [$min, $max]) {
                if (!array_key_exists('mcmt_' . $key, $post)) {
                    continue;
                }
                $value = (int)$post['mcmt_' . $key];
                $value = max($min, min($max, $value));
                ModoComments::setOption($key, (string)$value);
            }

            $selects = [
                'auto_append'       => ['posts', 'all', 'none'],
                'order'             => ['asc', 'desc'],
                'ip_mode'           => ['none', 'hash', 'full'],
                'captcha_mode'      => ['auto', 'none', 'own', 'hcaptcha', 'recaptcha', 'turnstile'],
                'own_style'         => ['auto', 'image', 'math'],
                'recaptcha_version' => ['v2', 'v3'],
            ];
            foreach ($selects as $key => $allowed) {
                if (isset($post['mcmt_' . $key]) && in_array((string)$post['mcmt_' . $key], $allowed, true)) {
                    ModoComments::setOption($key, (string)$post['mcmt_' . $key]);
                }
            }

            if (isset($post['mcmt_recaptcha_score'])) {
                $score = (float)$post['mcmt_recaptcha_score'];
                ModoComments::setOption('recaptcha_score', (string)max(0.0, min(1.0, $score)));
            }

            if (!empty($post['mcmt_secret_reset'])) {
                try {
                    ModoComments::setOption('secret', bin2hex(random_bytes(32)));
                } catch (\Throwable $e) {
                    ModoComments::setOption('secret', hash('sha256', microtime(true) . (string)mt_rand()));
                }
            }
        }

        // ---------------------------------------------------------------------
        // Plugin page rendering
        // ---------------------------------------------------------------------

        public static function render(): void
        {
            if (!ModoComments::isAdminUser()) {
                echo '<div class="card"><p>' . htmlspecialchars(ModoComments::t('You do not have permission to manage comments.'), ENT_QUOTES, 'UTF-8') . '</p></div>';
                return;
            }

            $view = self::getString('mcmt_view', 'list');
            $allowedViews = ['list', 'pending', 'approved', 'spam', 'trash', 'edit', 'reply', 'settings'];
            if (!in_array($view, $allowedViews, true)) {
                $view = 'list';
            }

            $csrf = ModoComments::csrf();
            $baseUrl = 'plugins.php?id=' . ModoComments::ID;

            echo '<div class="mcmt-admin">';
            echo '<div class="mcmt-admin__header">';
            echo '<div><h2 class="mcmt-admin__title">' . htmlspecialchars(ModoComments::t('Modo Comments'), ENT_QUOTES, 'UTF-8') . '</h2>';
            echo '<p class="mcmt-admin__subtitle">' . htmlspecialchars(ModoComments::t('Moderate comments, replies and spam protection.'), ENT_QUOTES, 'UTF-8') . '</p></div>';
            echo '<div class="mcmt-admin__header-links">';
            echo '<a class="btn btn-secondary" href="' . htmlspecialchars($baseUrl . '&mcmt_view=settings', ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(ModoComments::t('Settings'), ENT_QUOTES, 'UTF-8') . '</a>';
            echo '</div></div>';

            echo self::tabs($view, $baseUrl);
            echo self::noticeHtml();

            switch ($view) {
                case 'settings':
                    self::renderSettings($csrf, $baseUrl);
                    break;
                case 'edit':
                    self::renderEdit($csrf, $baseUrl);
                    break;
                case 'reply':
                    self::renderReply($csrf, $baseUrl);
                    break;
                case 'pending':
                case 'approved':
                case 'spam':
                case 'trash':
                    self::renderList($view, $csrf, $baseUrl);
                    break;
                default:
                    self::renderList('list', $csrf, $baseUrl);
            }

            echo '</div>';
        }

        private static function tabs(string $view, string $baseUrl): string
        {
            $counts = ModoComments_Repo::statusCounts();
            $items = [
                'list'     => [ModoComments::t('All'), $counts['all']],
                'pending'  => [ModoComments::t('Pending'), $counts['pending']],
                'approved' => [ModoComments::t('Approved'), $counts['approved']],
                'spam'     => [ModoComments::t('Spam'), $counts['spam']],
                'trash'    => [ModoComments::t('Trash'), $counts['trash']],
            ];

            $active = in_array($view, ['edit', 'reply'], true) ? 'list' : $view;
            $html = '<nav class="mcmt-tabs">';
            foreach ($items as $key => [$label, $count]) {
                $href = $baseUrl . '&mcmt_view=' . urlencode($key);
                $class = $active === $key ? ' active' : '';
                $html .= '<a class="mcmt-tab' . $class . '" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
                    . ' <span class="mcmt-tab__count">' . (int)$count . '</span></a>';
            }
            $html .= '<a class="mcmt-tab' . ($view === 'settings' ? ' active' : '') . '" href="' . htmlspecialchars($baseUrl . '&mcmt_view=settings', ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars(ModoComments::t('Settings'), ENT_QUOTES, 'UTF-8') . '</a>';
            $html .= '</nav>';

            return $html;
        }

        private static function renderList(string $view, string $csrf, string $baseUrl): void
        {
            $status = in_array($view, self::STATUSES, true) ? $view : self::getString('mcmt_status');
            if (!in_array($status, self::STATUSES, true)) {
                $status = '';
            }

            $filters = [
                'status'    => $status,
                'page_id'   => self::getInt('mcmt_page_id'),
                'q'         => self::getString('mcmt_q'),
                'date_from' => self::getString('mcmt_from'),
                'date_to'   => self::getString('mcmt_to'),
                'order'     => self::getString('mcmt_order', 'desc'),
            ];

            $perPage = 50;
            $pageNum = max(1, self::getInt('mcmt_page', 1));
            $total = ModoComments_Repo::countAdmin($filters);
            $pages = max(1, (int)ceil($total / $perPage));
            $pageNum = min($pageNum, $pages);

            $comments = ModoComments_Repo::adminList($filters, $perPage, ($pageNum - 1) * $perPage);
            $counts = ModoComments_Repo::statusCounts();
            $pagesList = ModoComments_Repo::pagesWithComments();

            echo self::renderListHtml([
                'view'      => $view,
                'csrf'      => $csrf,
                'baseUrl'   => $baseUrl,
                'filters'   => $filters,
                'comments'  => $comments,
                'total'     => $total,
                'pages'     => $pages,
                'pageNum'   => $pageNum,
                'perPage'   => $perPage,
                'counts'    => $counts,
                'pagesList' => $pagesList,
            ]);
        }

        private static function renderEdit(string $csrf, string $baseUrl): void
        {
            $id = self::getInt('cid');
            $comment = ModoComments_Repo::find($id);

            if (!$comment) {
                echo '<div class="mcmt-empty">' . htmlspecialchars(ModoComments::t('The comment could not be found.'), ENT_QUOTES, 'UTF-8') . '</div>';
                return;
            }

            echo self::renderEditHtml([
                'comment' => $comment,
                'csrf'    => $csrf,
                'baseUrl' => $baseUrl,
            ]);
        }

        private static function renderReply(string $csrf, string $baseUrl): void
        {
            $id = self::getInt('cid');
            $parent = ModoComments_Repo::find($id);

            if (!$parent) {
                echo '<div class="mcmt-empty">' . htmlspecialchars(ModoComments::t('The comment could not be found.'), ENT_QUOTES, 'UTF-8') . '</div>';
                return;
            }

            $page = ModoComments_Repo::findPage((int)$parent['page_id']);
            if (!$page) {
                echo '<div class="mcmt-empty">' . htmlspecialchars(ModoComments::t('The page could not be found.'), ENT_QUOTES, 'UTF-8') . '</div>';
                return;
            }

            echo self::renderReplyHtml([
                'parent'  => $parent,
                'page'    => $page,
                'csrf'    => $csrf,
                'baseUrl' => $baseUrl,
            ]);
        }

        private static function renderSettings(string $csrf, string $baseUrl): void
        {
            $settings = ModoComments::settings();
            $adminEmail = ModoComments::adminEmail();
            $warnings = self::settingsWarnings($settings, $adminEmail);

            echo self::renderSettingsHtml([
                'settings'   => $settings,
                'warnings'   => $warnings,
                'adminEmail' => $adminEmail,
                'csrf'       => $csrf,
                'baseUrl'    => $baseUrl,
            ]);
        }

        /** @return array<int,string> */
        private static function settingsWarnings(array $s, string $adminEmail): array
        {
            $warnings = [];
            $mode = (string)($s['captcha_mode'] ?? 'auto');

            if ($mode === 'hcaptcha' && (trim((string)($s['hcaptcha_site'] ?? '')) === '' || trim((string)($s['hcaptcha_secret'] ?? '')) === '')) {
                $warnings[] = ModoComments::t('hCaptcha is selected, but the site key or secret key is missing.');
            }
            if ($mode === 'recaptcha' && (trim((string)($s['recaptcha_site'] ?? '')) === '' || trim((string)($s['recaptcha_secret'] ?? '')) === '')) {
                $warnings[] = ModoComments::t('reCAPTCHA is selected, but the site key or secret key is missing.');
            }
            if ($mode === 'turnstile' && (trim((string)($s['turnstile_site'] ?? '')) === '' || trim((string)($s['turnstile_secret'] ?? '')) === '')) {
                $warnings[] = ModoComments::t('Turnstile is selected, but the site key or secret key is missing.');
            }

            if (in_array((string)($s['own_style'] ?? 'auto'), ['auto', 'image'], true) && !extension_loaded('gd')) {
                $warnings[] = ModoComments::t('GD is not available — the math question will be used.');
            }

            if (($s['notify_admin'] ?? '1') === '1'
                && trim((string)($s['notify_email'] ?? '')) === ''
                && $adminEmail === '') {
                $warnings[] = ModoComments::t('E-mail notifications are enabled, but no recipient address is configured.');
            }

            if (($s['privacy_enabled'] ?? '0') === '1' && trim((string)($s['privacy_url'] ?? '')) === '') {
                $warnings[] = ModoComments::t('Privacy policy acceptance is enabled, but no privacy policy URL is configured.');
            }

            $from = trim((string)($s['from_email'] ?? ''));
            if ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
                $warnings[] = ModoComments::t('The sender e-mail address is invalid.');
            }

            return $warnings;
        }

        // ---------------------------------------------------------------------
        // Dashboard widget / editor panel
        // ---------------------------------------------------------------------

        public static function dashboardWidget(): void
        {
            if (!ModoComments::isModerator()) {
                return;
            }

            $pending = ModoComments_Repo::pendingCount();
            $comments = ModoComments_Repo::adminList(['status' => 'pending'], 5, 0);
            $csrf = ModoComments::csrf();
            $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

            echo '<div class="card mcmt-dashboard">';
            echo '<div class="mcmt-dashboard__head">';
            echo '<h3 class="mcmt-dashboard__title">' . $esc(ModoComments::t('Comments')) . ' <span class="mcmt-badge mcmt-badge--pending">' . (int)$pending . '</span></h3>';
            if (ModoComments::isAdminUser()) {
                echo '<a class="mcmt-link" href="' . $esc('plugins.php?id=' . ModoComments::ID) . '">' . $esc(ModoComments::t('Manage comments')) . ' &rarr;</a>';
            }
            echo '</div>';

            echo self::noticeHtml();

            if ($comments === []) {
                echo '<p class="mcmt-muted">' . $esc(ModoComments::t('No comments are awaiting moderation.')) . '</p>';
                echo '</div>';
                return;
            }

            echo '<ul class="mcmt-dashboard__list">';
            foreach ($comments as $comment) {
                $id = (int)$comment['id'];
                $return = 'index.php';
                $approveUrl = 'index.php?' . http_build_query([
                    'mcmt_action' => 'approve',
                    'cid'         => $id,
                    'csrf'        => $csrf,
                    'return'      => $return,
                ]);
                $spamUrl = 'index.php?' . http_build_query([
                    'mcmt_action' => 'spam',
                    'cid'         => $id,
                    'csrf'        => $csrf,
                    'return'      => $return,
                ]);

                echo '<li class="mcmt-dashboard__item">';
                echo '<div class="mcmt-dashboard__author">' . $esc((string)$comment['author_name']) . '</div>';
                echo '<div class="mcmt-dashboard__excerpt">' . $esc(self::excerpt((string)$comment['content'], 130)) . '</div>';
                echo '<div class="mcmt-dashboard__meta">' . $esc((string)($comment['page_title'] ?? '')) . '</div>';
                echo '<div class="mcmt-dashboard__actions">';
                echo '<a class="mcmt-action mcmt-action--ok" href="' . $esc($approveUrl) . '">' . $esc(ModoComments::t('Approve')) . '</a>';
                echo '<a class="mcmt-action mcmt-action--danger" href="' . $esc($spamUrl) . '">' . $esc(ModoComments::t('Spam')) . '</a>';
                echo '</div>';
                echo '</li>';
            }
            echo '</ul>';
            echo '</div>';
        }

        private static function handlePageToggle(): void
        {
            if (basename((string)($_SERVER['PHP_SELF'] ?? '')) !== 'page-edit.php') {
                return;
            }
            if (!ModoComments::isModerator()) {
                return;
            }

            $pageId = self::getInt('id');
            if ($pageId <= 0) {
                return;
            }

            $csrf = (string)($_POST['csrf_token'] ?? '');
            if (!class_exists('\Core\Security') || !\Core\Security::verifyCsrfToken($csrf)) {
                return;
            }

            if ((string)($_POST['modo_comments_changed'] ?? '0') !== '1') {
                return;
            }

            if ((string)($_POST['action'] ?? '') === 'autosave') {
                return;
            }

            ModoComments_Repo::setPageEnabled($pageId, isset($_POST['modo_comments_enabled']) ? '1' : '0');

            if (class_exists('\Core\Audit')) {
                \Core\Audit::log('comment.admin.page_toggle', 'page:' . $pageId);
            }
            ModoComments::purgeCache();
        }

        private static function editorPanelHtml(int $pageId): string
        {
            if (!ModoComments::isModerator()) {
                return '';
            }

            $page = ModoComments_Repo::findPage($pageId);
            if (!$page || !in_array((string)($page['type'] ?? ''), ['post', 'page'], true)) {
                return '';
            }

            $comments = ModoComments_Repo::forPage($pageId, 8);
            $meta = ModoComments_Repo::pageEnabled($pageId);
            $enabled = $meta !== '0';
            $csrf = ModoComments::csrf();
            $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

            $html = '<div class="card mcmt-editor-panel" id="mcmt-editor-panel">';
            $html .= '<input type="hidden" name="modo_comments_panel" value="1">';
            $html .= '<input type="hidden" name="modo_comments_changed" value="0" data-mcmt-toggle-changed>';
            $html .= '<div class="mcmt-editor-panel__head">';
            $html .= '<h2 class="mcmt-editor-panel__title">' . $esc(ModoComments::t('Comments')) . '</h2>';
            if (ModoComments::isAdminUser()) {
                $html .= '<a class="mcmt-link" href="' . $esc('plugins.php?id=' . ModoComments::ID . '&mcmt_page_id=' . $pageId) . '">' . $esc(ModoComments::t('Manage all')) . ' &rarr;</a>';
            }
            $html .= '</div>';

            $html .= self::noticeHtml();

            $html .= '<label class="mcmt-switch">';
            $html .= '<input type="checkbox" name="modo_comments_enabled" value="1" data-mcmt-toggle-checkbox data-mcmt-toggle-initial="' . ($enabled ? '1' : '0') . '"' . ($enabled ? ' checked' : '') . '>';
            $html .= '<span>' . $esc(ModoComments::t('Enable comments for this entry')) . '</span>';
            $html .= '</label>';

            if ($comments === []) {
                $html .= '<p class="mcmt-muted">' . $esc(ModoComments::t('No comments for this entry yet.')) . '</p>';
                return $html . '</div>';
            }

            $html .= '<ul class="mcmt-editor-panel__list">';
            foreach ($comments as $comment) {
                $id = (int)$comment['id'];
                $return = 'page-edit.php?id=' . $pageId;
                $baseAction = 'page-edit.php?' . http_build_query([
                    'id'     => $pageId,
                    'cid'    => $id,
                    'csrf'   => $csrf,
                    'return' => $return,
                ]);

                $html .= '<li class="mcmt-editor-panel__item mcmt-editor-panel__item--' . $esc((string)$comment['status']) . '">';
                $html .= '<div class="mcmt-editor-panel__meta"><strong>' . $esc((string)$comment['author_name']) . '</strong>';
                $html .= ' <span class="mcmt-badge mcmt-badge--' . $esc((string)$comment['status']) . '">' . $esc(ModoComments::t(ucfirst((string)$comment['status']))) . '</span></div>';
                $html .= '<div class="mcmt-editor-panel__excerpt">' . $esc(self::excerpt((string)$comment['content'], 120)) . '</div>';
                $html .= '<div class="mcmt-editor-panel__actions">';
                if ((string)$comment['status'] !== 'approved') {
                    $html .= '<a class="mcmt-action mcmt-action--ok" href="' . $esc($baseAction . '&mcmt_action=approve') . '">' . $esc(ModoComments::t('Approve')) . '</a>';
                }
                if ((string)$comment['status'] !== 'spam') {
                    $html .= '<a class="mcmt-action mcmt-action--danger" href="' . $esc($baseAction . '&mcmt_action=spam') . '">' . $esc(ModoComments::t('Spam')) . '</a>';
                }
                $html .= '</div></li>';
            }
            $html .= '</ul>';
            $html .= '</div>';

            return $html;
        }

        // ---------------------------------------------------------------------
        // Assets / notices / redirects
        // ---------------------------------------------------------------------

        public static function headAssets(): void
        {
            $script = basename((string)($_SERVER['PHP_SELF'] ?? ''));
            $isPlugin = $script === 'plugins.php' && self::getString('id') === ModoComments::ID;
            $isDashboard = $script === 'index.php';
            $isEditor = $script === 'page-edit.php';

            if (!$isPlugin && !$isDashboard && !$isEditor) {
                return;
            }

            echo '<link rel="stylesheet" href="' . htmlspecialchars(ModoComments::assetUrl('admin.css'), ENT_QUOTES, 'UTF-8') . '">' . PHP_EOL;
        }

        public static function footerAssets(): void
        {
            $script = basename((string)($_SERVER['PHP_SELF'] ?? ''));
            $isPlugin = $script === 'plugins.php' && self::getString('id') === ModoComments::ID;
            $isDashboard = $script === 'index.php';
            $isEditor = $script === 'page-edit.php';

            if (!$isPlugin && !$isDashboard && !$isEditor) {
                return;
            }

            if ($isEditor) {
                $pageId = self::getInt('id');
                if ($pageId > 0) {
                    $panel = self::editorPanelHtml($pageId);
                    if ($panel !== '') {
                        echo '<div id="mcmt-editor-panel-src" hidden>' . $panel . '</div>' . PHP_EOL;
                        echo '<script>(function(){var p=document.getElementById("mcmt-editor-panel-src");if(!p)return;var f=document.getElementById("title");f=f?f.form:document.querySelector("form[method=\\"POST\\"]");if(!f)return;f.appendChild(p);p.hidden=false;var cb=p.querySelector("[data-mcmt-toggle-checkbox]");var ch=p.querySelector("[data-mcmt-toggle-changed]");if(cb&&ch){var initial=cb.getAttribute("data-mcmt-toggle-initial")||"0";cb.addEventListener("change",function(){ch.value=((cb.checked?"1":"0")===initial)?"0":"1";});}})();</script>' . PHP_EOL;
                    }
                }
            }

            $strings = json_encode([
                'confirmDelete' => ModoComments::t('Are you sure? This cannot be undone.'),
                'selectOne'    => ModoComments::t('Select at least one comment.'),
                'apply'        => ModoComments::t('Apply'),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            echo '<script>window.ModoCommentsAdminL10n=' . $strings . ';</script>' . PHP_EOL;
            echo '<script src="' . htmlspecialchars(ModoComments::assetUrl('admin.js'), ENT_QUOTES, 'UTF-8') . '" defer></script>' . PHP_EOL;
        }

        public static function noticeHtml(): string
        {
            $message = self::getString('mcmt_msg');
            if ($message === '') {
                return '';
            }

            $map = [
                'saved'          => ['success', ModoComments::t('Saved.')],
                'approved'       => ['success', ModoComments::t('Comment approved.')],
                'pending'        => ['success', ModoComments::t('Comment moved to pending.')],
                'spam'           => ['success', ModoComments::t('Comment marked as spam.')],
                'trash'          => ['success', ModoComments::t('Comment moved to trash.')],
                'restored'       => ['success', ModoComments::t('Comment restored.')],
                'deleted'        => ['success', ModoComments::t('Comment deleted permanently.')],
                'replied'        => ['success', ModoComments::t('Reply posted.')],
                'settings'       => ['success', ModoComments::t('Settings saved.')],
                'bulk'           => ['success', ModoComments::t('Bulk action completed.')],
                'cleanup'        => ['success', ModoComments::t('Cleanup completed.')],
                'privacy_deleted'=> ['success', ModoComments::t('Comments for this e-mail address were deleted.')],
                'purged'         => ['success', ModoComments::t('All plugin data has been removed.')],
                'test_ok'        => ['success', ModoComments::t('Test e-mail sent successfully.')],
                'test_err'       => ['error', ModoComments::t('The test e-mail could not be sent.')],
                'csrf'           => ['error', ModoComments::t('Invalid security token. Please try again.')],
                'capability'     => ['error', ModoComments::t('You do not have permission to perform this action.')],
                'notfound'       => ['error', ModoComments::t('The comment could not be found.')],
                'invalid'        => ['error', ModoComments::t('Invalid request.')],
            ];

            [$type, $text] = $map[$message] ?? ['info', $message];
            $detail = trim(self::getString('mcmt_detail'));
            if ($detail !== '') {
                $text .= ' ' . $detail;
            }

            return '<div class="mcmt-notice mcmt-notice--' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</div>';
        }

        private static function redirectBack(string $default, string $message = '', string $detail = ''): void
        {
            $return = (string)($_REQUEST['return'] ?? '');
            if ($return !== '' && preg_match('/^[a-z0-9_.-]+\.php(\?[a-z0-9_&=%\.\-+]*)?$/i', $return) === 1) {
                $target = $return;
            } else {
                $target = $default;
            }

            if ($message !== '') {
                $target = ModoComments::addQuery($target, [
                    'mcmt_msg'    => $message,
                    'mcmt_detail' => $detail !== '' ? $detail : null,
                ]);
            }

            $url = ModoComments::adminUrl($target);
            if (!headers_sent()) {
                header('Location: ' . $url, true, 303);
            }
            exit;
        }

        private static function exportCsv(): void
        {
            $filters = [
                'status'    => self::getString('mcmt_status'),
                'page_id'   => self::getInt('mcmt_page_id'),
                'q'         => self::getString('mcmt_q'),
                'date_from' => self::getString('mcmt_from'),
                'date_to'   => self::getString('mcmt_to'),
                'order'     => self::getString('mcmt_order', 'desc'),
            ];

            $rows = ModoComments_Repo::adminList($filters, 10000, 0);

            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="modo-comments-' . date('Ymd-His') . '.csv"');
            header('Cache-Control: no-store, private');

            $out = fopen('php://output', 'w');
            if ($out === false) {
                exit;
            }

            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['ID', 'Status', 'Author', 'E-mail', 'Website', 'Page', 'Comment', 'Created', 'Reported', 'Privacy accepted', 'Privacy version', 'Privacy accepted at'], ',', '"', '\\');

            foreach ($rows as $row) {
                $values = [
                    (string)$row['id'],
                    (string)$row['status'],
                    (string)$row['author_name'],
                    (string)$row['author_email'],
                    (string)$row['author_url'],
                    (string)($row['page_title'] ?? ''),
                    (string)$row['content'],
                    (string)$row['created_at'],
                    !empty($row['reported']) ? '1' : '0',
                    !empty($row['privacy_accepted']) ? '1' : '0',
                    (string)($row['privacy_version'] ?? ''),
                    (string)($row['privacy_accepted_at'] ?? ''),
                ];
                fputcsv($out, array_map([self::class, 'csvCell'], $values), ',', '"', '\\');
            }

            fclose($out);
            exit;
        }

        private static function csvCell(string $value): string
        {
            $value = str_replace(["\r\n", "\r"], "\n", $value);
            $trimmed = ltrim($value, " \t");
            if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
                return "'" . $value;
            }
            return $value;
        }

        private static function excerpt(string $text, int $length): string
        {
            $text = trim((string)preg_replace('/\s+/u', ' ', strip_tags($text)));
            if (function_exists('mb_strlen') && mb_strlen($text) > $length) {
                return mb_substr($text, 0, $length) . '…';
            }
            return $text;
        }

        private static function getString(string $key, string $default = ''): string
        {
            $value = $_GET[$key] ?? null;
            return is_scalar($value) ? (string)$value : $default;
        }

        private static function getInt(string $key, int $default = 0): int
        {
            $value = $_GET[$key] ?? null;
            return is_scalar($value) ? (int)$value : $default;
        }

        private static function renderListHtml(array $vars): string
        {
            extract($vars, EXTR_SKIP);
        /** @var string $view */
        /** @var string $csrf */
        /** @var string $baseUrl */
        /** @var array<string,mixed> $filters */
        /** @var array<int,array<string,mixed>> $comments */
        /** @var int $total */
        /** @var int $pages */
        /** @var int $pageNum */
        /** @var int $perPage */
        /** @var array<string,int> $counts */
        /** @var array<int,array<string,mixed>> $pagesList */

        $t = static fn(string $key, array $args = []): string => ModoComments_I18n::t($key, $args);
        $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

        $statusLabels = [
            'pending'  => $t('Pending'),
            'approved' => $t('Approved'),
            'spam'     => $t('Spam'),
            'trash'    => $t('Trash'),
        ];

        $currentUrl = $baseUrl . '&mcmt_view=' . urlencode($view) . '&' . http_build_query(array_filter([
            'mcmt_status'  => $filters['status'],
            'mcmt_page_id' => $filters['page_id'] ?: null,
            'mcmt_q'       => $filters['q'],
            'mcmt_from'    => $filters['date_from'],
            'mcmt_to'      => $filters['date_to'],
            'mcmt_order'   => $filters['order'],
            'mcmt_page'    => $pageNum > 1 ? $pageNum : null,
        ]));

        $actionUrl = static function (string $action, int $id) use ($csrf, $currentUrl): string {
            return 'plugins.php?' . http_build_query([
                'id'          => ModoComments::ID,
                'mcmt_action' => $action,
                'cid'         => $id,
                'csrf'        => $csrf,
                'return'      => $currentUrl,
            ]);
        };

        $pageUrl = static function (array $row): string {
            $page = [
                'id'        => (int)$row['page_id'],
                'slug'      => (string)($row['page_slug'] ?? ''),
                'type'      => (string)($row['page_type'] ?? 'post'),
                'parent_id' => (int)($row['page_parent_id'] ?? 0),
            ];
            return ModoComments::pageUrl($page);
        };

            ob_start();
            ?>


<div class="mcmt-toolbar">
    <form class="mcmt-filters" method="get" action="plugins.php">
        <input type="hidden" name="id" value="<?= $esc(ModoComments::ID) ?>">
        <input type="hidden" name="mcmt_view" value="<?= $esc($view) ?>">

        <?php if ($view === 'list'): ?>
            <label class="mcmt-filter">
                <span><?= $esc($t('Status')) ?></span>
                <select name="mcmt_status">
                    <option value=""><?= $esc($t('All')) ?></option>
                    <?php foreach ($statusLabels as $key => $label): ?>
                        <option value="<?= $esc($key) ?>"<?= $filters['status'] === $key ? ' selected' : '' ?>><?= $esc($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>

        <label class="mcmt-filter">
            <span><?= $esc($t('Post')) ?></span>
            <select name="mcmt_page_id">
                <option value="0"><?= $esc($t('All')) ?></option>
                <?php foreach ($pagesList as $p): ?>
                    <option value="<?= (int)$p['id'] ?>"<?= (int)$filters['page_id'] === (int)$p['id'] ? ' selected' : '' ?>>
                        <?= $esc((string)$p['title']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>

        <label class="mcmt-filter mcmt-filter--search">
            <span><?= $esc($t('Search')) ?></span>
            <input type="search" name="mcmt_q" value="<?= $esc((string)$filters['q']) ?>" placeholder="<?= $esc($t('Name, e-mail or content')) ?>">
        </label>

        <label class="mcmt-filter">
            <span><?= $esc($t('From')) ?></span>
            <input type="date" name="mcmt_from" value="<?= $esc((string)$filters['date_from']) ?>">
        </label>

        <label class="mcmt-filter">
            <span><?= $esc($t('To')) ?></span>
            <input type="date" name="mcmt_to" value="<?= $esc((string)$filters['date_to']) ?>">
        </label>

        <label class="mcmt-filter">
            <span><?= $esc($t('Order')) ?></span>
            <select name="mcmt_order">
                <option value="desc"<?= $filters['order'] === 'desc' ? ' selected' : '' ?>><?= $esc($t('Newest first')) ?></option>
                <option value="asc"<?= $filters['order'] === 'asc' ? ' selected' : '' ?>><?= $esc($t('Oldest first')) ?></option>
            </select>
        </label>

        <div class="mcmt-filter-actions">
            <button class="btn btn-primary" type="submit"><?= $esc($t('Filter')) ?></button>
            <a class="btn btn-secondary" href="<?= $esc($baseUrl . '&mcmt_view=' . urlencode($view)) ?>"><?= $esc($t('Reset')) ?></a>
        </div>
    </form>
</div>

<div class="mcmt-list-actions">
    <form class="mcmt-bulk-form" method="post" action="" id="mcmt-bulk-form">
        <input type="hidden" name="mcmt_bulk" value="1">
        <input type="hidden" name="mcmt_csrf" value="<?= $esc($csrf) ?>">
        <input type="hidden" name="return" value="<?= $esc($currentUrl) ?>">

        <select name="mcmt_bulk_action" required>
            <option value=""><?= $esc($t('Bulk actions')) ?></option>
            <option value="approve"><?= $esc($t('Approve')) ?></option>
            <option value="pending"><?= $esc($t('Move to pending')) ?></option>
            <option value="spam"><?= $esc($t('Mark as spam')) ?></option>
            <option value="trash"><?= $esc($t('Move to trash')) ?></option>
            <option value="delete"><?= $esc($t('Delete permanently')) ?></option>
        </select>
        <button class="btn btn-secondary" type="submit"><?= $esc($t('Apply')) ?></button>
    </form>

    <div class="mcmt-list-actions__right">
        <span class="mcmt-muted"><?= $esc(sprintf($t('%d comments'), (int)$total)) ?></span>
        <a class="btn btn-secondary" href="<?= $esc('plugins.php?' . http_build_query(array_merge([
            'id'   => ModoComments::ID,
            'csrf' => $csrf,
            'mcmt_export' => 1,
            'mcmt_status' => $filters['status'],
            'mcmt_page_id' => $filters['page_id'] ?: null,
            'mcmt_q' => $filters['q'],
            'mcmt_from' => $filters['date_from'],
            'mcmt_to' => $filters['date_to'],
            'mcmt_order' => $filters['order'],
        ]))) ?>"><?= $esc($t('Export CSV')) ?></a>
        <?php if ($view === 'spam' || $view === 'trash'): ?>
            <a class="mcmt-action mcmt-action--danger" data-mcmt-confirm="<?= $esc($t('Are you sure? This cannot be undone.')) ?>"
               href="<?= $esc('plugins.php?' . http_build_query([
                   'id'         => ModoComments::ID,
                   'mcmt_empty' => $view,
                   'csrf'       => $csrf,
               ])) ?>"><?= $esc($view === 'spam' ? $t('Empty spam') : $t('Empty trash')) ?></a>
        <?php endif; ?>
    </div>
</div>

<?php if ($comments === []): ?>
    <div class="mcmt-empty"><?= $esc($t('No comments found.')) ?></div>
<?php else: ?>
    <div class="mcmt-table-wrap">
        <table class="mcmt-table">
            <thead>
                <tr>
                    <th style="width:34px;"><input type="checkbox" id="mcmt-select-all" form="mcmt-bulk-form" aria-label="<?= $esc($t('Select all')) ?>"></th>
                    <th><?= $esc($t('Author')) ?></th>
                    <th><?= $esc($t('Comment')) ?></th>
                    <th><?= $esc($t('Post')) ?></th>
                    <th><?= $esc($t('Date')) ?></th>
                    <th><?= $esc($t('Status')) ?></th>
                    <th style="text-align:right;"><?= $esc($t('Actions')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($comments as $comment): ?>
                    <?php
                    $id = (int)$comment['id'];
                    $status = (string)$comment['status'];
                    $excerpt = trim((string)preg_replace('/\s+/u', ' ', strip_tags((string)$comment['content'])));
                    if (function_exists('mb_strlen') && mb_strlen($excerpt) > 180) {
                        $excerpt = mb_substr($excerpt, 0, 180) . '…';
                    }
                    ?>
                    <tr>
                        <td><input type="checkbox" name="ids[]" value="<?= $id ?>" form="mcmt-bulk-form" aria-label="<?= $esc(sprintf($t('Select comment #%d'), $id)) ?>"></td>
                        <td>
                            <strong><?= $esc((string)$comment['author_name']) ?></strong>
                            <?php if (!empty($comment['author_email'])): ?>
                                <div class="mcmt-sub"><?= $esc((string)$comment['author_email']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($comment['user_id'])): ?>
                                <span class="mcmt-badge mcmt-badge--user"><?= $esc($t('CMS user')) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="mcmt-excerpt"><?= $esc($excerpt) ?></div>
                            <div class="mcmt-sub">
                                <a href="<?= $esc('plugins.php?' . http_build_query(['id' => ModoComments::ID, 'mcmt_view' => 'edit', 'cid' => $id])) ?>"><?= $esc($t('Edit')) ?></a>
                                <span aria-hidden="true">·</span>
                                <a href="<?= $esc('plugins.php?' . http_build_query(['id' => ModoComments::ID, 'mcmt_view' => 'reply', 'cid' => $id])) ?>"><?= $esc($t('Reply')) ?></a>
                            </div>
                            <?php if (!empty($comment['reported'])): ?>
                                <span class="mcmt-badge mcmt-badge--reported"><?= $esc($t('Reported')) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($comment['privacy_accepted'])): ?>
                                <span class="mcmt-badge mcmt-badge--privacy"><?= $esc($t('Privacy accepted')) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($comment['spam_reason'])): ?>
                                <span class="mcmt-sub"><?= $esc(sprintf($t('Spam reason: %s'), (string)$comment['spam_reason'])) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($comment['page_title'])): ?>
                                <a href="<?= $esc($pageUrl($comment)) ?>" target="_blank" rel="noopener noreferrer"><?= $esc((string)$comment['page_title']) ?></a>
                            <?php else: ?>
                                <span class="mcmt-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td><time datetime="<?= $esc((string)$comment['created_at']) ?>"><?= $esc(date('d.m.Y H:i', strtotime((string)$comment['created_at']) ?: time())) ?></time></td>
                        <td><span class="mcmt-badge mcmt-badge--<?= $esc($status) ?>"><?= $esc($statusLabels[$status] ?? $status) ?></span></td>
                        <td class="mcmt-actions">
                            <?php if ($status !== 'approved'): ?>
                                <a class="mcmt-action mcmt-action--ok" href="<?= $esc($actionUrl('approve', $id)) ?>"><?= $esc($t('Approve')) ?></a>
                            <?php endif; ?>
                            <?php if ($status !== 'pending'): ?>
                                <a class="mcmt-action" href="<?= $esc($actionUrl('pending', $id)) ?>"><?= $esc($t('Pending')) ?></a>
                            <?php endif; ?>
                            <?php if ($status !== 'spam'): ?>
                                <a class="mcmt-action mcmt-action--danger" href="<?= $esc($actionUrl('spam', $id)) ?>"><?= $esc($t('Spam')) ?></a>
                            <?php endif; ?>
                            <?php if ($status !== 'trash'): ?>
                                <a class="mcmt-action" href="<?= $esc($actionUrl('trash', $id)) ?>"><?= $esc($t('Trash')) ?></a>
                            <?php endif; ?>
                            <a class="mcmt-action mcmt-action--delete" data-mcmt-confirm="<?= $esc($t('Are you sure? This cannot be undone.')) ?>" href="<?= $esc($actionUrl('delete', $id)) ?>"><?= $esc($t('Delete')) ?></a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php if ($pages > 1): ?>
        <nav class="mcmt-pagination" aria-label="<?= $esc($t('Pagination')) ?>">
            <?php
            $link = static function (int $number) use ($baseUrl, $view, $filters): string {
                return 'plugins.php?' . http_build_query(array_filter([
                    'id'           => ModoComments::ID,
                    'mcmt_view'    => $view,
                    'mcmt_status'  => $filters['status'],
                    'mcmt_page_id' => $filters['page_id'] ?: null,
                    'mcmt_q'       => $filters['q'],
                    'mcmt_from'    => $filters['date_from'],
                    'mcmt_to'      => $filters['date_to'],
                    'mcmt_order'   => $filters['order'],
                    'mcmt_page'    => $number,
                ]));
            };

            if ($pageNum > 1): ?>
                <a class="mcmt-page" href="<?= $esc($link($pageNum - 1)) ?>">&larr;</a>
            <?php endif;

            for ($i = 1; $i <= $pages; $i++):
                if ($pages > 9 && $i > 2 && $i < $pages - 1 && abs($i - $pageNum) > 2) {
                    if ($i === 3 || $i === $pages - 2) {
                        echo '<span class="mcmt-page mcmt-page--gap">…</span>';
                    }
                    continue;
                }
                ?>
                <a class="mcmt-page<?= $i === $pageNum ? ' is-current' : '' ?>" href="<?= $esc($link($i)) ?>"<?= $i === $pageNum ? ' aria-current="page"' : '' ?>><?= $i ?></a>
            <?php endfor;

            if ($pageNum < $pages): ?>
                <a class="mcmt-page" href="<?= $esc($link($pageNum + 1)) ?>">&rarr;</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>

<?php
            return (string)ob_get_clean();
        }


        private static function renderEditHtml(array $vars): string
        {
            extract($vars, EXTR_SKIP);
        /** @var array<string,mixed> $comment */
        /** @var string $csrf */
        /** @var string $baseUrl */

        $t = static fn(string $key, array $args = []): string => ModoComments_I18n::t($key, $args);
        $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $id = (int)$comment['id'];
        $return = 'plugins.php?id=' . ModoComments::ID . '&mcmt_view=list';
        $page = ModoComments_Repo::findPage((int)$comment['page_id']);
        $pageUrl = $page ? ModoComments::pageUrl($page) : '';

        $statuses = [
            'pending'  => $t('Pending'),
            'approved' => $t('Approved'),
            'spam'     => $t('Spam'),
            'trash'    => $t('Trash'),
        ];

            ob_start();
            ?>


<div class="mcmt-edit">
    <div class="mcmt-edit__back">
        <a class="btn btn-secondary" href="<?= $esc($return) ?>">&larr; <?= $esc($t('Back to comments')) ?></a>
    </div>

    <div class="mcmt-edit__grid">
        <form class="mcmt-card" method="post" action="<?= $esc('plugins.php?id=' . ModoComments::ID . '&mcmt_view=edit&cid=' . $id) ?>">
            <input type="hidden" name="mcmt_save_comment" value="1">
            <input type="hidden" name="mcmt_csrf" value="<?= $esc($csrf) ?>">
            <input type="hidden" name="cid" value="<?= $id ?>">
            <input type="hidden" name="return" value="<?= $esc($return) ?>">

            <h2 class="mcmt-card__title"><?= $esc($t('Edit comment')) ?> #<?= $id ?></h2>

            <div class="mcmt-form-grid">
                <label class="mcmt-field">
                    <span><?= $esc($t('Author')) ?></span>
                    <input type="text" name="author_name" value="<?= $esc((string)$comment['author_name']) ?>" maxlength="80" required>
                </label>

                <label class="mcmt-field">
                    <span><?= $esc($t('E-mail')) ?></span>
                    <input type="email" name="author_email" value="<?= $esc((string)$comment['author_email']) ?>">
                </label>
            </div>

            <label class="mcmt-field">
                <span><?= $esc($t('Website')) ?></span>
                <input type="url" name="author_url" value="<?= $esc((string)($comment['author_url'] ?? '')) ?>" placeholder="https://">
            </label>

            <label class="mcmt-field">
                <span><?= $esc($t('Status')) ?></span>
                <select name="status">
                    <?php foreach ($statuses as $key => $label): ?>
                        <option value="<?= $esc($key) ?>"<?= (string)$comment['status'] === $key ? ' selected' : '' ?>><?= $esc($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <label class="mcmt-field">
                <span><?= $esc($t('Comment')) ?></span>
                <textarea name="content" rows="10" required><?= $esc((string)$comment['content']) ?></textarea>
            </label>

            <label class="mcmt-check">
                <input type="checkbox" name="notify" value="1"<?= !empty($comment['notify']) ? ' checked' : '' ?>>
                <span><?= $esc($t('Notify the author about replies')) ?></span>
            </label>

            <div class="mcmt-form-actions">
                <button class="btn btn-primary" type="submit"><?= $esc($t('Save changes')) ?></button>
                <a class="btn btn-secondary" href="<?= $esc($return) ?>"><?= $esc($t('Cancel')) ?></a>
            </div>
        </form>

        <aside class="mcmt-card mcmt-card--meta">
            <h3 class="mcmt-card__title"><?= $esc($t('Details')) ?></h3>
            <dl class="mcmt-dl">
                <dt><?= $esc($t('Post')) ?></dt>
                <dd>
                    <?php if ($page && $pageUrl !== ''): ?>
                        <a href="<?= $esc($pageUrl) ?>" target="_blank" rel="noopener noreferrer"><?= $esc((string)$page['title']) ?></a>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </dd>
                <dt><?= $esc($t('Created')) ?></dt>
                <dd><?= $esc(date('d.m.Y H:i', strtotime((string)$comment['created_at']) ?: time())) ?></dd>
                <?php if (!empty($comment['updated_at'])): ?>
                    <dt><?= $esc($t('Updated')) ?></dt>
                    <dd><?= $esc(date('d.m.Y H:i', strtotime((string)$comment['updated_at']) ?: time())) ?></dd>
                <?php endif; ?>
                <dt><?= $esc($t('Reported')) ?></dt>
                <dd><?= !empty($comment['reported']) ? $esc($t('Yes')) : $esc($t('No')) ?></dd>
                <dt><?= $esc($t('Privacy accepted')) ?></dt>
                <dd><?= !empty($comment['privacy_accepted']) ? $esc($t('Yes')) : $esc($t('No')) ?></dd>
                <?php if (!empty($comment['privacy_version'])): ?>
                    <dt><?= $esc($t('Privacy version')) ?></dt>
                    <dd><?= $esc((string)$comment['privacy_version']) ?></dd>
                <?php endif; ?>
                <?php if (!empty($comment['privacy_accepted_at'])): ?>
                    <dt><?= $esc($t('Privacy accepted at')) ?></dt>
                    <dd><?= $esc(date('d.m.Y H:i', strtotime((string)$comment['privacy_accepted_at']) ?: time())) ?></dd>
                <?php endif; ?>
                <?php if (!empty($comment['spam_reason'])): ?>
                    <dt><?= $esc($t('Spam reason')) ?></dt>
                    <dd><?= $esc((string)$comment['spam_reason']) ?></dd>
                <?php endif; ?>
                <?php if (!empty($comment['ip_address'])): ?>
                    <dt><?= $esc($t('IP address')) ?></dt>
                    <dd><code><?= $esc((string)$comment['ip_address']) ?></code></dd>
                <?php elseif (!empty($comment['ip_hash'])): ?>
                    <dt><?= $esc($t('IP hash')) ?></dt>
                    <dd><code><?= $esc(substr((string)$comment['ip_hash'], 0, 16)) ?>…</code></dd>
                <?php endif; ?>
            </dl>

            <div class="mcmt-meta-actions">
                <a class="btn btn-secondary" href="<?= $esc('plugins.php?' . http_build_query(['id' => ModoComments::ID, 'mcmt_view' => 'reply', 'cid' => $id])) ?>"><?= $esc($t('Reply')) ?></a>
                <?php if (!empty($pageUrl)): ?>
                    <a class="btn btn-secondary" href="<?= $esc($pageUrl . '#comment-' . $id) ?>" target="_blank" rel="noopener noreferrer"><?= $esc($t('View')) ?></a>
                <?php endif; ?>
            </div>
        </aside>
    </div>
</div>

<?php
            return (string)ob_get_clean();
        }


        private static function renderReplyHtml(array $vars): string
        {
            extract($vars, EXTR_SKIP);
        /** @var array<string,mixed> $parent */
        /** @var array<string,mixed> $page */
        /** @var string $csrf */
        /** @var string $baseUrl */

        $t = static fn(string $key, array $args = []): string => ModoComments_I18n::t($key, $args);
        $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $id = (int)$parent['id'];
        $return = 'plugins.php?id=' . ModoComments::ID . '&mcmt_view=list';
        $pageUrl = ModoComments::pageUrl($page);

            ob_start();
            ?>


<div class="mcmt-edit">
    <div class="mcmt-edit__back">
        <a class="btn btn-secondary" href="<?= $esc($return) ?>">&larr; <?= $esc($t('Back to comments')) ?></a>
    </div>

    <div class="mcmt-card mcmt-card--parent">
        <h2 class="mcmt-card__title"><?= $esc($t('Reply to comment')) ?> #<?= $id ?></h2>
        <div class="mcmt-quote">
            <div class="mcmt-quote__meta">
                <strong><?= $esc((string)$parent['author_name']) ?></strong>
                <span><?= $esc(date('d.m.Y H:i', strtotime((string)$parent['created_at']) ?: time())) ?></span>
            </div>
            <div class="mcmt-quote__content"><?= nl2br($esc((string)$parent['content'])) ?></div>
            <div class="mcmt-quote__link">
                <a href="<?= $esc($pageUrl . '#comment-' . $id) ?>" target="_blank" rel="noopener noreferrer"><?= $esc((string)$page['title']) ?></a>
            </div>
        </div>
    </div>

    <form class="mcmt-card" method="post" action="<?= $esc('plugins.php?id=' . ModoComments::ID . '&mcmt_view=reply&cid=' . $id) ?>">
        <input type="hidden" name="mcmt_reply" value="1">
        <input type="hidden" name="mcmt_csrf" value="<?= $esc($csrf) ?>">
        <input type="hidden" name="parent_id" value="<?= $id ?>">
        <input type="hidden" name="return" value="<?= $esc($return) ?>">

        <label class="mcmt-field">
            <span><?= $esc($t('Your reply')) ?></span>
            <textarea name="content" rows="8" required></textarea>
        </label>

        <label class="mcmt-check">
            <input type="checkbox" name="notify_parent" value="1"<?= !empty($parent['notify']) ? ' checked' : '' ?>>
            <span><?= $esc($t('Send an e-mail notification to the comment author')) ?></span>
        </label>

        <div class="mcmt-form-actions">
            <button class="btn btn-primary" type="submit"><?= $esc($t('Publish reply')) ?></button>
            <a class="btn btn-secondary" href="<?= $esc($return) ?>"><?= $esc($t('Cancel')) ?></a>
        </div>
    </form>
</div>

<?php
            return (string)ob_get_clean();
        }


        private static function renderSettingsHtml(array $vars): string
        {
            extract($vars, EXTR_SKIP);
        /** @var array<string,string> $settings */
        /** @var array<int,string> $warnings */
        /** @var string $adminEmail */
        /** @var string $csrf */
        /** @var string $baseUrl */

        $t = static fn(string $key, array $args = []): string => ModoComments_I18n::t($key, $args);
        $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

        $val = static fn(string $key, string $default = ''): string => (string)($settings[$key] ?? $default);
        $checked = static fn(string $key): string => $val($key, '0') === '1' ? ' checked' : '';
        $selected = static fn(string $key, string $value): string => $val($key) === $value ? ' selected' : '';
        $settingsUrl = 'plugins.php?id=' . ModoComments::ID . '&mcmt_view=settings';

            ob_start();
            ?>


<?php if ($warnings !== []): ?>
    <div class="mcmt-notice mcmt-notice--warning">
        <strong><?= $esc($t('Configuration warnings')) ?></strong>
        <ul class="mcmt-warning-list">
            <?php foreach ($warnings as $warning): ?>
                <li><?= $esc($warning) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form class="mcmt-settings" method="post" action="<?= $esc($settingsUrl) ?>">
    <input type="hidden" name="mcmt_settings" value="1">
    <input type="hidden" name="mcmt_csrf" value="<?= $esc($csrf) ?>">
    <input type="hidden" name="return" value="<?= $esc($settingsUrl) ?>">

    <section class="mcmt-card">
        <h2 class="mcmt-card__title"><?= $esc($t('General')) ?></h2>

        <label class="mcmt-check mcmt-check--strong">
            <input type="checkbox" name="mcmt_enabled" value="1"<?= $checked('enabled') ?>>
            <span><?= $esc($t('Enable comments')) ?></span>
        </label>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span><?= $esc($t('Automatically show comments')) ?></span>
                <select name="mcmt_auto_append">
                    <option value="posts"<?= $selected('auto_append', 'posts') ?>><?= $esc($t('On posts')) ?></option>
                    <option value="all"<?= $selected('auto_append', 'all') ?>><?= $esc($t('On posts and pages')) ?></option>
                    <option value="none"<?= $selected('auto_append', 'none') ?>><?= $esc($t('Only via template function or shortcode')) ?></option>
                </select>
            </label>

            <label class="mcmt-field">
                <span><?= $esc($t('Close comments after (days)')) ?></span>
                <input type="number" name="mcmt_close_after_days" min="0" max="3650" value="<?= $esc($val('close_after_days', '0')) ?>">
                <small><?= $esc($t('0 means comments never close automatically.')) ?></small>
            </label>
        </div>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span><?= $esc($t('Comments per page')) ?></span>
                <input type="number" name="mcmt_per_page" min="1" max="100" value="<?= $esc($val('per_page', '20')) ?>">
            </label>

            <label class="mcmt-field">
                <span><?= $esc($t('Order')) ?></span>
                <select name="mcmt_order">
                    <option value="asc"<?= $selected('order', 'asc') ?>><?= $esc($t('Oldest first')) ?></option>
                    <option value="desc"<?= $selected('order', 'desc') ?>><?= $esc($t('Newest first')) ?></option>
                </select>
            </label>
        </div>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span><?= $esc($t('Maximum comment length')) ?></span>
                <input type="number" name="mcmt_max_length" min="10" max="20000" value="<?= $esc($val('max_length', '5000')) ?>">
            </label>

            <label class="mcmt-field">
                <span><?= $esc($t('Minimum comment length')) ?></span>
                <input type="number" name="mcmt_min_length" min="0" max="1000" value="<?= $esc($val('min_length', '2')) ?>">
            </label>
        </div>

        <div class="mcmt-check-grid">
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_require_login" value="1"<?= $checked('require_login') ?>>
                <span><?= $esc($t('Require login to comment')) ?></span>
            </label>
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_require_name_email" value="1"<?= $checked('require_name_email') ?>>
                <span><?= $esc($t('Require name and e-mail')) ?></span>
            </label>
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_allow_website" value="1"<?= $checked('allow_website') ?>>
                <span><?= $esc($t('Allow website field')) ?></span>
            </label>
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_allow_notify" value="1"<?= $checked('allow_notify') ?>>
                <span><?= $esc($t('Allow reply notifications')) ?></span>
            </label>
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_allow_remember" value="1"<?= $checked('allow_remember') ?>>
                <span><?= $esc($t('Allow remembering guest details')) ?></span>
            </label>
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_allow_replies" value="1"<?= $checked('allow_replies') ?>>
                <span><?= $esc($t('Allow threaded replies')) ?></span>
            </label>
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_gravatar" value="1"<?= $checked('gravatar') ?>>
                <span><?= $esc($t('Use Gravatar avatars (otherwise initials)')) ?></span>
            </label>
        </div>

        <label class="mcmt-field mcmt-field--narrow">
            <span><?= $esc($t('Maximum reply depth')) ?></span>
            <input type="number" name="mcmt_max_depth" min="1" max="10" value="<?= $esc($val('max_depth', '3')) ?>">
        </label>
    </section>

    <section class="mcmt-card">
        <h2 class="mcmt-card__title"><?= $esc($t('Moderation')) ?></h2>

        <div class="mcmt-check-grid">
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_moderation" value="1"<?= $checked('moderation') ?>>
                <span><?= $esc($t('Hold new comments for moderation')) ?></span>
            </label>
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_auto_approve_users" value="1"<?= $checked('auto_approve_users') ?>>
                <span><?= $esc($t('Auto-approve comments from logged-in users')) ?></span>
            </label>
        </div>
    </section>

    <section class="mcmt-card">
        <h2 class="mcmt-card__title"><?= $esc($t('Captcha and anti-spam')) ?></h2>

        <label class="mcmt-field">
            <span><?= $esc($t('Captcha mode')) ?></span>
            <select name="mcmt_captcha_mode">
                <option value="auto"<?= $selected('captcha_mode', 'auto') ?>><?= $esc($t('Automatic (recommended)')) ?></option>
                <option value="own"<?= $selected('captcha_mode', 'own') ?>><?= $esc($t('Built-in question')) ?></option>
                <option value="hcaptcha"<?= $selected('captcha_mode', 'hcaptcha') ?>>hCaptcha</option>
                <option value="recaptcha"<?= $selected('captcha_mode', 'recaptcha') ?>>Google reCAPTCHA</option>
                <option value="turnstile"<?= $selected('captcha_mode', 'turnstile') ?>>Cloudflare Turnstile</option>
                <option value="none"<?= $selected('captcha_mode', 'none') ?>><?= $esc($t('None (not recommended)')) ?></option>
            </select>
            <small><?= $esc($t('Automatic uses the first configured provider and falls back to the built-in question.')) ?></small>
        </label>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span><?= $esc($t('Built-in captcha style')) ?></span>
                <select name="mcmt_own_style">
                    <option value="auto"<?= $selected('own_style', 'auto') ?>><?= $esc($t('Automatic (image when GD is available)')) ?></option>
                    <option value="image"<?= $selected('own_style', 'image') ?>><?= $esc($t('Image (characters)')) ?></option>
                    <option value="math"<?= $selected('own_style', 'math') ?>><?= $esc($t('Math question')) ?></option>
                </select>
                <small><?= extension_loaded('gd') ? $esc($t('GD is available.')) : $esc($t('GD is not available — the math question will be used.')) ?></small>
            </label>

            <label class="mcmt-field">
                <span><?= $esc($t('Captcha code length')) ?></span>
                <input type="number" name="mcmt_own_length" min="4" max="6" value="<?= $esc($val('own_length', '5')) ?>">
            </label>
        </div>

        <label class="mcmt-field mcmt-field--narrow">
            <span><?= $esc($t('Captcha validity (seconds)')) ?></span>
            <input type="number" name="mcmt_own_ttl" min="60" max="3600" value="<?= $esc($val('own_ttl', '900')) ?>">
        </label>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span>hCaptcha <?= $esc($t('site key')) ?></span>
                <input type="text" name="mcmt_hcaptcha_site" value="<?= $esc($val('hcaptcha_site')) ?>" autocomplete="off">
            </label>
            <label class="mcmt-field">
                <span>hCaptcha <?= $esc($t('secret key')) ?></span>
                <input type="password" name="mcmt_hcaptcha_secret" value="<?= $esc($val('hcaptcha_secret')) ?>" autocomplete="off">
            </label>
        </div>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span>reCAPTCHA <?= $esc($t('site key')) ?></span>
                <input type="text" name="mcmt_recaptcha_site" value="<?= $esc($val('recaptcha_site')) ?>" autocomplete="off">
            </label>
            <label class="mcmt-field">
                <span>reCAPTCHA <?= $esc($t('secret key')) ?></span>
                <input type="password" name="mcmt_recaptcha_secret" value="<?= $esc($val('recaptcha_secret')) ?>" autocomplete="off">
            </label>
        </div>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span>reCAPTCHA <?= $esc($t('version')) ?></span>
                <select name="mcmt_recaptcha_version">
                    <option value="v2"<?= $selected('recaptcha_version', 'v2') ?>>v2</option>
                    <option value="v3"<?= $selected('recaptcha_version', 'v3') ?>>v3</option>
                </select>
            </label>
            <label class="mcmt-field">
                <span>reCAPTCHA v3 <?= $esc($t('score threshold')) ?></span>
                <input type="number" step="0.1" min="0" max="1" name="mcmt_recaptcha_score" value="<?= $esc($val('recaptcha_score', '0.5')) ?>">
            </label>
        </div>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span>Turnstile <?= $esc($t('site key')) ?></span>
                <input type="text" name="mcmt_turnstile_site" value="<?= $esc($val('turnstile_site')) ?>" autocomplete="off">
            </label>
            <label class="mcmt-field">
                <span>Turnstile <?= $esc($t('secret key')) ?></span>
                <input type="password" name="mcmt_turnstile_secret" value="<?= $esc($val('turnstile_secret')) ?>" autocomplete="off">
            </label>
        </div>

        <div class="mcmt-check-grid">
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_honeypot" value="1"<?= $checked('honeypot') ?>>
                <span><?= $esc($t('Enable honeypot field')) ?></span>
            </label>
        </div>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span><?= $esc($t('Minimum seconds before submit')) ?></span>
                <input type="number" name="mcmt_min_seconds" min="0" max="60" value="<?= $esc($val('min_seconds', '3')) ?>">
            </label>
            <label class="mcmt-field">
                <span><?= $esc($t('Maximum links in a comment')) ?></span>
                <input type="number" name="mcmt_moderate_links" min="0" max="100" value="<?= $esc($val('moderate_links', '2')) ?>">
            </label>
        </div>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span><?= $esc($t('Rate limit: comments')) ?></span>
                <input type="number" name="mcmt_rate_max" min="1" max="1000" value="<?= $esc($val('rate_max', '5')) ?>">
            </label>
            <label class="mcmt-field">
                <span><?= $esc($t('Rate limit window (seconds)')) ?></span>
                <input type="number" name="mcmt_rate_window" min="60" max="86400" value="<?= $esc($val('rate_window', '3600')) ?>">
            </label>
        </div>

        <label class="mcmt-field">
            <span><?= $esc($t('Blocked words (one per line)')) ?></span>
            <textarea name="mcmt_blocked_words" rows="4"><?= $esc($val('blocked_words')) ?></textarea>
        </label>
    </section>

    <section class="mcmt-card">
        <h2 class="mcmt-card__title"><?= $esc($t('E-mail notifications')) ?></h2>

        <div class="mcmt-check-grid">
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_notify_admin" value="1"<?= $checked('notify_admin') ?>>
                <span><?= $esc($t('Notify the administrator about new comments')) ?></span>
            </label>
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_notify_commenter" value="1"<?= $checked('notify_commenter') ?>>
                <span><?= $esc($t('Notify the author when a comment is approved')) ?></span>
            </label>
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_notify_parent" value="1"<?= $checked('notify_parent') ?>>
                <span><?= $esc($t('Notify the author about replies')) ?></span>
            </label>
            <label class="mcmt-check">
                <input type="checkbox" name="mcmt_reply_to_commenter" value="1"<?= $checked('reply_to_commenter') ?>>
                <span><?= $esc($t('Set Reply-To to the comment author')) ?></span>
            </label>
        </div>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span><?= $esc($t('Notification recipient')) ?></span>
                <input type="email" name="mcmt_notify_email" value="<?= $esc($val('notify_email')) ?>" placeholder="<?= $esc($adminEmail) ?>">
                <small><?= $esc($t('Leave empty to use the first administrator address.')) ?></small>
            </label>
            <label class="mcmt-field">
                <span><?= $esc($t('Sender e-mail (optional)')) ?></span>
                <input type="email" name="mcmt_from_email" value="<?= $esc($val('from_email')) ?>">
                <small><?= $esc($t('Leave empty to use the global Modo CMS sender.')) ?></small>
            </label>
        </div>
    </section>

    <section class="mcmt-card">
        <h2 class="mcmt-card__title"><?= $esc($t('Privacy')) ?></h2>

        <label class="mcmt-check mcmt-check--strong">
            <input type="checkbox" name="mcmt_privacy_enabled" value="1"<?= $checked('privacy_enabled') ?>>
            <span><?= $esc($t('Require privacy policy acceptance before commenting')) ?></span>
        </label>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span><?= $esc($t('Privacy policy URL')) ?></span>
                <input type="text" name="mcmt_privacy_url" value="<?= $esc($val('privacy_url')) ?>" placeholder="/privacy lub https://example.com/privacy">
            </label>
            <label class="mcmt-field">
                <span><?= $esc($t('Privacy policy version')) ?></span>
                <input type="text" name="mcmt_privacy_version" value="<?= $esc($val('privacy_version')) ?>" placeholder="2026-12-11 / v2">
                <small><?= $esc($t('Stored with each comment for audit purposes.')) ?></small>
            </label>
        </div>

        <label class="mcmt-field">
            <span><?= $esc($t('Privacy policy label')) ?></span>
            <textarea name="mcmt_privacy_label" rows="2" placeholder="<?= $esc($t('I have read the {policy} and accept the processing of my data for the purpose of publishing this comment.')) ?>"><?= $esc($val('privacy_label')) ?></textarea>
            <small><?= $esc($t('Use {policy} where the link to the privacy policy should appear. Leave empty for the default text.')) ?></small>
        </label>

        <p class="mcmt-muted">
            <?= $esc($t('The GDPR requires clear privacy information. A consent checkbox is only one possible legal basis; decide with your lawyer whether consent or legitimate interest applies to your comments.')) ?>
        </p>

        <div class="mcmt-form-grid">
            <label class="mcmt-field">
                <span><?= $esc($t('IP address storage')) ?></span>
                <select name="mcmt_ip_mode">
                    <option value="none"<?= $selected('ip_mode', 'none') ?>><?= $esc($t('Do not store')) ?></option>
                    <option value="hash"<?= $selected('ip_mode', 'hash') ?>><?= $esc($t('Store a hash (recommended)')) ?></option>
                    <option value="full"<?= $selected('ip_mode', 'full') ?>><?= $esc($t('Store the full IP address')) ?></option>
                </select>
            </label>
            <label class="mcmt-field">
                <span><?= $esc($t('Retention period (days)')) ?></span>
                <input type="number" name="mcmt_retention_days" min="1" max="3650" value="<?= $esc($val('retention_days', '90')) ?>">
                <small><?= $esc($t('Applies to spam, trash and stored IP data.')) ?></small>
            </label>
        </div>

        <label class="mcmt-check">
            <input type="checkbox" name="mcmt_secret_reset" value="1">
            <span><?= $esc($t('Regenerate the signing secret (invalidates old e-mail links)')) ?></span>
        </label>
    </section>

    <div class="mcmt-form-actions mcmt-form-actions--sticky">
        <button class="btn btn-primary" type="submit"><?= $esc($t('Save settings')) ?></button>
        <a class="btn btn-secondary" href="<?= $esc('plugins.php?id=' . ModoComments::ID) ?>"><?= $esc($t('Back to comments')) ?></a>
    </div>
</form>

<section class="mcmt-card">
    <h2 class="mcmt-card__title"><?= $esc($t('Tools')) ?></h2>

    <div class="mcmt-tools-grid">
        <form class="mcmt-tool" method="post" action="<?= $esc($settingsUrl) ?>">
            <input type="hidden" name="mcmt_test_mail" value="1">
            <input type="hidden" name="mcmt_csrf" value="<?= $esc($csrf) ?>">
            <input type="hidden" name="return" value="<?= $esc($settingsUrl) ?>">
            <h3><?= $esc($t('Send a test e-mail')) ?></h3>
            <label class="mcmt-field">
                <span><?= $esc($t('Recipient')) ?></span>
                <input type="email" name="email" value="<?= $esc($adminEmail) ?>" placeholder="admin@example.com">
            </label>
            <button class="btn btn-secondary" type="submit"><?= $esc($t('Send test e-mail')) ?></button>
        </form>

        <form class="mcmt-tool" method="post" action="<?= $esc($settingsUrl) ?>">
            <input type="hidden" name="mcmt_cleanup" value="1">
            <input type="hidden" name="mcmt_csrf" value="<?= $esc($csrf) ?>">
            <input type="hidden" name="return" value="<?= $esc($settingsUrl) ?>">
            <h3><?= $esc($t('Cleanup old data')) ?></h3>
            <p class="mcmt-muted"><?= $esc($t('Removes old spam/trash entries and clears stored IP data according to the retention period.')) ?></p>
            <button class="btn btn-secondary" type="submit"><?= $esc($t('Run cleanup now')) ?></button>
        </form>
    </div>

    <div class="mcmt-danger">
        <h3><?= $esc($t('Privacy and data removal')) ?></h3>

        <form class="mcmt-inline-form" method="post" action="<?= $esc($settingsUrl) ?>">
            <input type="hidden" name="mcmt_privacy_delete" value="1">
            <input type="hidden" name="mcmt_csrf" value="<?= $esc($csrf) ?>">
            <input type="hidden" name="return" value="<?= $esc($settingsUrl) ?>">
            <label class="mcmt-field">
                <span><?= $esc($t('Delete all comments by e-mail address')) ?></span>
                <input type="email" name="email" placeholder="user@example.com" required>
            </label>
            <button class="btn btn-secondary" type="submit" data-mcmt-confirm="<?= $esc($t('Are you sure? This cannot be undone.')) ?>"><?= $esc($t('Delete comments')) ?></button>
        </form>

        <form class="mcmt-inline-form" method="post" action="<?= $esc($settingsUrl) ?>">
            <input type="hidden" name="mcmt_purge_data" value="1">
            <input type="hidden" name="mcmt_csrf" value="<?= $esc($csrf) ?>">
            <input type="hidden" name="return" value="<?= $esc('plugins.php?id=' . ModoComments::ID) ?>">
            <label class="mcmt-check">
                <input type="checkbox" name="confirm" value="1" required>
                <span><?= $esc($t('I understand that all comments and plugin settings will be permanently removed.')) ?></span>
            </label>
            <button class="btn btn-danger-ghost" type="submit" data-mcmt-confirm="<?= $esc($t('Are you sure? This cannot be undone.')) ?>"><?= $esc($t('Remove all plugin data')) ?></button>
        </form>
    </div>
</section>

<?php
            return (string)ob_get_clean();
        }
    }
}

/**
 * Main plugin controller: bootstrapping, settings, tokens and shared helpers.
 */
if (!class_exists('ModoComments')) {

    final class ModoComments
    {
        public const VERSION = '1.2.0';
        public const ID = 'modo-comments';
        public const PREFIX = 'mcmt_';
        public const REPO_URL = 'https://github.com/ModoCMS-Plugins/plugin-modo-comments';

        private static bool $booted = false;

        /** @var array<string,string>|null */
        private static ?array $settingsCache = null;

        /** @var array<string,string> */
        private static array $defaults = [
            'enabled'            => '1',
            'auto_append'        => 'posts',
            'close_after_days'   => '0',
            'require_login'      => '0',
            'require_name_email' => '1',
            'allow_website'      => '1',
            'allow_notify'       => '1',
            'allow_replies'      => '1',
            'max_depth'          => '3',
            'per_page'           => '20',
            'order'              => 'asc',
            'max_length'         => '5000',
            'min_length'         => '2',
            'allow_remember'     => '1',
            'moderation'         => '1',
            'auto_approve_users' => '1',
            'notify_admin'       => '1',
            'notify_commenter'   => '1',
            'notify_parent'      => '1',
            'reply_to_commenter' => '1',
            'notify_email'       => '',
            'from_email'         => '',
            'blocked_words'      => '',
            'moderate_links'     => '2',
            'captcha_mode'       => 'auto',
            'own_style'          => 'auto',
            'own_length'         => '5',
            'own_ttl'            => '900',
            'honeypot'           => '1',
            'min_seconds'        => '3',
            'rate_max'           => '5',
            'rate_window'        => '3600',
            'hcaptcha_site'      => '',
            'hcaptcha_secret'    => '',
            'recaptcha_site'     => '',
            'recaptcha_secret'   => '',
            'recaptcha_version'  => 'v2',
            'recaptcha_score'    => '0.5',
            'turnstile_site'     => '',
            'turnstile_secret'   => '',
            'ip_mode'            => 'hash',
            'retention_days'     => '90',
            'gravatar'           => '0',
            'privacy_enabled'    => '0',
            'privacy_url'        => '',
            'privacy_label'      => '',
            'privacy_version'    => '',
            'secret'             => '',
            'asset_version'      => '',
            'last_cleanup'       => '',
        ];

        public static function init(): void
        {
            if (self::$booted) {
                return;
            }
            self::$booted = true;

            ModoComments_Repo::ensureTables();
            self::maybeUpgrade();
            self::register();

            if (defined('IN_ADMIN') && IN_ADMIN === true) {
                ModoComments_Admin::init();
            } else {
                ModoComments_Frontend::init();
            }
        }

        private static function register(): void
        {
            if (function_exists('register_plugin')) {
                register_plugin(
                    self::ID,
                    'Modo Comments',
                    self::VERSION,
                    'multicolor-rgb',
                    self::REPO_URL,
                    'Komentarze do wpisów i stron: wątki, moderacja, captcha, powiadomienia e-mail i narzędzia prywatności.',
                    'settings',
                    'ModoComments_Admin::render'
                );
            }

            if (defined('IN_ADMIN') && IN_ADMIN === true
                && function_exists('createSideMenu')
                && class_exists('\Core\Auth')
                && \Core\Auth::can('manage_settings')) {
                createSideMenu(
                    self::ID,
                    self::t('Comments'),
                    self::ID,
                    '<svg class="nav-icon" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M8 10h8m-8 4h5m-9 6V6a2 2 0 012-2h12a2 2 0 012 2v10a2 2 0 01-2 2H7l-4 4z"/></svg>'
                );
            }
        }

        private static function maybeUpgrade(): void
        {
            if (self::opt('asset_version') !== self::VERSION) {
                self::purgeCache();
                self::setOption('asset_version', self::VERSION);
            }

            $last = self::opt('last_cleanup');
            if ($last === '' || strtotime($last) < time() - 86400) {
                // Opportunistic housekeeping: never on every request.
                if (random_int(1, 30) === 1) {
                    ModoComments_Repo::cleanup(self::int('retention_days', 90));
                    self::setOption('last_cleanup', date('Y-m-d H:i:s'));
                }
            }
        }

        /** @return array<string,string> */
        public static function settings(): array
        {
            if (self::$settingsCache !== null) {
                return self::$settingsCache;
            }

            $settings = self::$defaults;
            try {
                $db = \Core\Database::getConnection();
                $rows = $db->query("SELECT key, value FROM settings WHERE key GLOB 'mcmt_*'")->fetchAll() ?: [];
                foreach ($rows as $row) {
                    $key = (string)$row['key'];
                    if (str_starts_with($key, self::PREFIX)) {
                        $name = substr($key, strlen(self::PREFIX));
                        if ($name !== '') {
                            $settings[$name] = (string)$row['value'];
                        }
                    }
                }
            } catch (\Throwable $e) {
                self::log($e, 'Modo Comments: settings read failed');
            }

            self::$settingsCache = $settings;
            return $settings;
        }

        public static function clearSettingsCache(): void
        {
            self::$settingsCache = null;
        }

        public static function opt(string $key, ?string $default = null): string
        {
            $settings = self::settings();
            if (array_key_exists($key, $settings)) {
                return (string)$settings[$key];
            }

            return (string)($default ?? self::$defaults[$key] ?? '');
        }

        public static function bool(string $key, ?bool $default = null): bool
        {
            $fallback = $default !== null ? ($default ? '1' : '0') : (self::$defaults[$key] ?? '0');
            return self::opt($key, $fallback) === '1';
        }

        public static function int(string $key, ?int $default = null): int
        {
            $fallback = $default !== null ? (string)$default : (self::$defaults[$key] ?? '0');
            return (int)self::opt($key, $fallback);
        }

        public static function setOption(string $key, string $value): void
        {
            try {
                $db = \Core\Database::getConnection();
                $stmt = $db->prepare("
                    INSERT INTO settings (key, value) VALUES (:key, :value)
                    ON CONFLICT(key) DO UPDATE SET value = :value2
                ");
                $stmt->execute([
                    ':key'    => self::PREFIX . $key,
                    ':value'  => $value,
                    ':value2' => $value,
                ]);
                if (self::$settingsCache !== null) {
                    self::$settingsCache[$key] = $value;
                }
            } catch (\Throwable $e) {
                self::log($e, 'Modo Comments: settings write failed');
            }
        }

        public static function deleteOption(string $key): void
        {
            try {
                $db = \Core\Database::getConnection();
                $db->prepare("DELETE FROM settings WHERE key = :key")
                    ->execute([':key' => self::PREFIX . $key]);
                if (self::$settingsCache !== null) {
                    unset(self::$settingsCache[$key]);
                }
            } catch (\Throwable $e) {
                self::log($e, 'Modo Comments: settings delete failed');
            }
        }

        public static function deleteAllSettings(): void
        {
            try {
                $db = \Core\Database::getConnection();
                $db->prepare("DELETE FROM settings WHERE key GLOB :prefix")
                    ->execute([':prefix' => self::PREFIX . '*']);
                self::clearSettingsCache();
            } catch (\Throwable $e) {
                self::log($e, 'Modo Comments: settings purge failed');
            }
        }

        /** Installation secret used for signed tokens and IP hashing. */
        public static function secret(): string
        {
            $secret = self::opt('secret');
            if ($secret === '') {
                try {
                    $secret = bin2hex(random_bytes(32));
                } catch (\Throwable $e) {
                    $secret = hash('sha256', microtime(true) . (string)mt_rand());
                }
                self::setOption('secret', $secret);
            }
            return $secret;
        }

        public static function token(string $action, int $id, int $expires = 0): string
        {
            return hash_hmac('sha256', $action . '|' . $id . '|' . $expires, self::secret());
        }

        public static function verifyToken(string $action, int $id, string $token, int $expires = 0): bool
        {
            if ($token === '') {
                return false;
            }

            $expected = self::token($action, $id, $expires);
            return hash_equals($expected, $token);
        }

        public static function addQuery(string $url, array $params): string
        {
            $fragment = '';
            if (str_contains($url, '#')) {
                [$url, $fragment] = explode('#', $url, 2);
                $fragment = '#' . $fragment;
            }

            $query = [];
            $path = $url;
            if (str_contains($url, '?')) {
                [$path, $queryString] = explode('?', $url, 2);
                parse_str($queryString, $query);
            }

            foreach ($params as $key => $value) {
                if ($value === null || $value === '') {
                    unset($query[$key]);
                } else {
                    $query[$key] = $value;
                }
            }

            $queryString = http_build_query($query);
            return $path . ($queryString !== '' ? '?' . $queryString : '') . $fragment;
        }

        public static function moderationUrl(string $action, int $id): string
        {
            $expires = time() + (14 * 86400);
            $token = self::token('moderate:' . $action, $id, $expires);

            return self::absoluteUrl('/?' . http_build_query([
                'modo_comment_action' => $action,
                'cid'                 => $id,
                'expires'             => $expires,
                'token'               => $token,
            ]));
        }

        public static function unsubscribeUrl(int $id): string
        {
            return self::absoluteUrl('/?' . http_build_query([
                'modo_comment_unsubscribe' => $id,
                'token'                    => self::token('unsubscribe', $id),
            ]));
        }

        public static function reportUrl(array $page, int $id): string
        {
            return self::addQuery(self::pageUrl($page), [
                'modo_comment_report' => $id,
                'token'               => self::token('report', $id),
            ]);
        }

        public static function assetUrl(string $file): string
        {
            $base = class_exists('\Core\Router') ? rtrim(\Core\Router::getBaseSubdirectory(), '/') : '';
            return $base . '/plugins/' . self::ID . '/assets/' . ltrim($file, '/')
                . '?v=' . rawurlencode(self::VERSION);
        }

        public static function adminUrl(string $path = ''): string
        {
            $base = class_exists('\Core\Router') ? rtrim(\Core\Router::getBaseSubdirectory(), '/') : '';
            $path = ltrim($path, '/');
            return $base . '/admin' . ($path !== '' ? '/' . $path : '');
        }

        public static function absoluteUrl(string $path): string
        {
            if (preg_match('#^https?://#i', $path) === 1) {
                return $path;
            }

            $base = '';
            if (class_exists('\Core\Router')) {
                $base = rtrim((string)\Core\Router::getSiteUrl(), '/');
            }

            return $base . '/' . ltrim($path, '/');
        }

        public static function adminAbsoluteUrl(string $path = ''): string
        {
            $base = '';
            if (class_exists('\Core\Router')) {
                $base = rtrim((string)\Core\Router::getSiteUrl(), '/');
            }

            return $base . '/admin/' . ltrim($path, '/');
        }

        public static function pageUrl(array $page): string
        {
            if (function_exists('page_url')) {
                return (string)page_url($page, false);
            }
            return '/';
        }

        public static function siteName(): string
        {
            $name = class_exists('\Core\Router') ? trim((string)\Core\Router::getOption('site_title', '')) : '';
            return $name !== '' ? $name : 'Modo CMS';
        }

        public static function adminEmail(): string
        {
            try {
                $db = \Core\Database::getConnection();
                $stmt = $db->prepare("SELECT email FROM users WHERE role = 'admin' AND email <> '' ORDER BY id ASC LIMIT 1");
                $stmt->execute();
                $email = trim((string)$stmt->fetchColumn());
                return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
            } catch (\Throwable $e) {
                return '';
            }
        }

        /** @return array<string,mixed>|null */
        public static function currentUser(): ?array
        {
            if (!class_exists('\Core\Auth') || !\Core\Auth::check()) {
                return null;
            }

            try {
                $user = \Core\Auth::user();
                return is_array($user) ? $user : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        public static function isModerator(): bool
        {
            return class_exists('\Core\Auth') && \Core\Auth::check() && \Core\Auth::can('manage_pages');
        }

        public static function isAdminUser(): bool
        {
            return class_exists('\Core\Auth') && \Core\Auth::check() && \Core\Auth::can('manage_settings');
        }

        public static function csrf(): string
        {
            return class_exists('\Core\Security') ? \Core\Security::generateCsrfToken() : '';
        }

        public static function purgeCache(): void
        {
            if (class_exists('\Core\PageCache')) {
                try {
                    \Core\PageCache::purge();
                } catch (\Throwable $e) {
                    // ignore
                }
            }
        }

        public static function requestPath(): string
        {
            $path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
            $base = class_exists('\Core\Router') ? rtrim((string)\Core\Router::getBaseSubdirectory(), '/') : '';
            if ($base !== '' && str_starts_with($path, $base)) {
                $path = substr($path, strlen($base));
            }
            $path = '/' . trim((string)$path, '/');
            return $path === '' ? '/' : $path;
        }

        public static function normalizePath(string $path): string
        {
            $path = (string)(parse_url($path, PHP_URL_PATH) ?: $path);
            $base = class_exists('\Core\Router') ? rtrim((string)\Core\Router::getBaseSubdirectory(), '/') : '';
            if ($base !== '' && str_starts_with($path, $base)) {
                $path = substr($path, strlen($base));
            }
            $path = '/' . trim($path, '/');
            return $path === '' ? '/' : $path;
        }

        public static function log(\Throwable $e, string $context = ''): void
        {
            if (class_exists('\Core\Logger')) {
                try {
                    \Core\Logger::exception($e, $context !== '' ? $context : 'Modo Comments error');
                    return;
                } catch (\Throwable $ignored) {
                    // fall through
                }
            }

            error_log('[Modo Comments] ' . $context . ': ' . $e->getMessage());
        }

        public static function logMessage(string $message): void
        {
            if (class_exists('\Core\Logger')) {
                try {
                    \Core\Logger::info('Modo Comments', ['message' => $message]);
                    return;
                } catch (\Throwable $e) {
                    // fall through
                }
            }

            error_log('[Modo Comments] ' . $message);
        }

        public static function t(string $key, array $args = []): string
        {
            return ModoComments_I18n::t($key, $args);
        }

        public static function e(string $key, array $args = []): void
        {
            ModoComments_I18n::e($key, $args);
        }
    }
}


if (class_exists('ModoComments')) {
    ModoComments::init();
}
