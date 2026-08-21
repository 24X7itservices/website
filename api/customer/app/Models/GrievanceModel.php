<?php

namespace App\Models;

use CodeIgniter\Model;

class GrievanceModel extends Model
{
    protected $table            = 'grievances';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $allowedFields    = [
        'ticket_number',
        'client_employee_id',
        'project_id',
        'assigned_engineer_id',
        'category',
        'subject',
        'description',
        'priority',
        'status',
        'resolution_remarks',
        'resolved_at',
        'closed_at'
    ];

    protected $useTimestamps = false; // Using database timestamps

    /**
     * Generate unique ticket number format (e.g., TKT-2627-0001)
     */
    public function generateTicketNumber(): string
    {
        $year = date('y');
        $nextYear = date('y', strtotime('+1 year'));
        $prefix = "TKT-{$year}{$nextYear}-";

        $lastRecord = $this->like('ticket_number', $prefix, 'after')
                           ->orderBy('id', 'DESC')
                           ->first();

        if ($lastRecord) {
            $lastNumber = (int) substr($lastRecord['ticket_number'], strrpos($lastRecord['ticket_number'], '-') + 1);
            $newNumber = str_pad((string)($lastNumber + 1), 4, '0', STR_PAD_LEFT);
        } else {
            $newNumber = '0001';
        }

        return $prefix . $newNumber;
    }

    /**
     * Fetch all grievances for a client with assigned engineer details
     */
    public function getClientGrievances(string $clientEmployeeId): array
    {
        $builder = $this->db->table('grievances g');
        $builder->select('
            g.id,
            g.ticket_number,
            g.client_employee_id,
            g.project_id,
            g.assigned_engineer_id,
            g.category,
            g.subject,
            g.description,
            g.priority,
            g.status,
            g.resolution_remarks,
            g.created_at,
            g.resolved_at,
            g.closed_at,
            u.name as engineer_name,
            u.phone as engineer_phone,
            u.email as engineer_email
        ');
        $builder->join('users u', 'u.client_employee_id = g.assigned_engineer_id', 'left');
        $builder->where('g.client_employee_id', $clientEmployeeId);
        $builder->orderBy('g.id', 'DESC');

        return $builder->get()->getResultArray();
    }
}