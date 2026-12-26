<?php
declare(strict_types=1);

/** In-app notification bell (notifications table). */
final class Inbox
{
    public const TYPES = [
        'booking_created'     => ['New booking',  'text-emerald-600 bg-emerald-50'],
        'booking_confirmed'   => ['Confirmed',    'text-emerald-600 bg-emerald-50'],
        'booking_cancelled'   => ['Cancelled',    'text-rose-600 bg-rose-50'],
        'booking_rescheduled' => ['Rescheduled',  'text-sky-600 bg-sky-50'],
        'sync_error'          => ['Sync error',   'text-amber-700 bg-amber-50'],
        'security'            => ['Security',     'text-amber-700 bg-amber-50'],
    ];

    public static function add(int $userId, string $type, string $title, string $body = '', string $url = '', ?int $bookingId = null): void
    {
        try {
            Database::insert('notifications', [
                'user_id'    => $userId,
                'type'       => substr($type, 0, 30),
                'title'      => mb_substr($title, 0, 200),
                'body'       => mb_substr($body, 0, 500),
                'url'        => mb_substr($url, 0, 500),
                'booking_id' => $bookingId,
            ]);
        } catch (Throwable $e) {
            log_message('app', 'Inbox add failed: ' . $e->getMessage());
        }
    }

    /** Booking activity goes to the host and every active Super Admin (once each). */
    public static function forBooking(array $b, string $type, string $title, string $body): void
    {
        $ids = [(int) $b['user_id'] => true];
        foreach (Database::fetchAll("SELECT id FROM users WHERE role = 'admin' AND is_active = 1") as $r) {
            $ids[(int) $r['id']] = true;
        }
        foreach (array_keys($ids) as $uid) {
            self::add($uid, $type, $title, $body, url('admin/bookings.php', ['view' => (int) $b['id']]), (int) $b['id']);
        }
    }

    public static function unreadCount(int $userId): int
    {
        return (int) Database::value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$userId]);
    }

    public static function latest(int $userId, int $limit = 8, int $offset = 0): array
    {
        return Database::fetchAll(
            'SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)) . ' OFFSET ' . max(0, $offset),
            [$userId]
        );
    }

    public static function markAllRead(int $userId): int
    {
        return Database::execute('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0', [$userId]);
    }

    /** Mark one item read (only the recipient's own) and return its URL. */
    public static function open(int $userId, int $id): ?string
    {
        $row = Database::fetch('SELECT url FROM notifications WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($row === null) {
            return null;
        }
        Database::execute('UPDATE notifications SET is_read = 1 WHERE id = ?', [$id]);
        return $row['url'] !== '' ? $row['url'] : null;
    }

    /** Housekeeping: drop read items older than 90 days. */
    public static function prune(): int
    {
        return Database::execute('DELETE FROM notifications WHERE is_read = 1 AND created_at < (UTC_TIMESTAMP() - INTERVAL 90 DAY)');
    }
}
