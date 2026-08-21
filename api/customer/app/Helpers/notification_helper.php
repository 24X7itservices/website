<?php

if (!function_exists('create_notification')) {
    /**
     * Inserts a single or broadcast notification.
     *
     * @param int|null $userId       Numeric ID of the recipient (users.id) or NULL for all users/admins
     * @param string   $type         Notification category (e.g. 'support', 'service_request')
     * @param string   $title        Short title
     * @param string   $message      Readable description
     * @param array    $payload      Metadata (e.g. redirect URL, ticket ID, etc.)
     * @param string   $priority     'low' | 'medium' | 'high' | 'critical'
     * @param string   $channel      'in_app'
     */
    function create_notification(?int $userId, string $type, string $title, string $message, array $payload = [], string $priority = 'medium', string $channel = 'in_app'): bool
    {
        $db = \Config\Database::connect();
        return $db->table('notifications')->insert([
            'user_id'    => $userId,
            'type'       => $type,
            'title'      => $title,
            'message'    => $message,
            'payload'    => !empty($payload) ? json_encode($payload) : null,
            'priority'   => $priority,
            'channel'    => $channel,
            'status'     => 'sent',
            'read_at'    => null,
            'created_at' => date('Y-m-d H:i:s')
        ]);
    }
}

if (!function_exists('notify_admins_and_engineer')) {
    /**
     * Dispatches notifications to all Admins and optionally the assigned engineer.
     */
    function notify_admins_and_engineer(string $type, string $title, string $message, array $payload, ?string $assignedEngineerCode = null, string $priority = 'medium')
    {
        $db = \Config\Database::connect();

        // 1. Fetch all Admin User IDs
        $admins = $db->table('users')
                     ->select('id')
                     ->where('role', 'admin')
                     ->get()
                     ->getResultArray();

        $targetUserIds = array_column($admins, 'id');

        // 2. Fetch Assigned Engineer ID if present
        if (!empty($assignedEngineerCode)) {
            $engineer = $db->table('users')
                           ->select('id')
                           ->where('client_employee_id', $assignedEngineerCode)
                           ->get()
                           ->getRowArray();
            if ($engineer && !in_array($engineer['id'], $targetUserIds)) {
                $targetUserIds[] = $engineer['id'];
            }
        }

        // 3. Insert notification for each recipient
        foreach ($targetUserIds as $uId) {
            create_notification((int)$uId, $type, $title, $message, $payload, $priority);
        }
    }
}

if (!function_exists('get_user_numeric_id')) {
    /**
     * Resolves numeric users.id from client_employee_id string (e.g. 'CLI0008')
     */
    function get_user_numeric_id(string $clientEmployeeId): ?int
    {
        $db = \Config\Database::connect();
        $user = $db->table('users')
                   ->select('id')
                   ->where('client_employee_id', $clientEmployeeId)
                   ->get()
                   ->getRowArray();

        return $user ? (int)$user['id'] : null;
    }
}