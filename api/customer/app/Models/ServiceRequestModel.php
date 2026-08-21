<?php

namespace App\Models;

use CodeIgniter\Model;

class ServiceRequestModel extends Model
{
    protected $table            = 'service_requests';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $allowedFields    = [
        'request_number',
        'client_employee_id',
        'project_id',
        'assigned_engineer_id',
        'service_category',
        'service_title',
        'service_description',
        'priority',
        'preferred_date',
        'preferred_time_slot',
        'service_location',
        'status',
        'quotation_reference_number',
        'admin_remarks',
        'scheduled_at',
        'completed_at'
    ];

    /**
     * Generate format: REQ-2627-0001
     */
    public function generateRequestNumber(): string
    {
        $year = date('y');
        $nextYear = date('y', strtotime('+1 year'));
        $prefix = "REQ-{$year}{$nextYear}-";

        $lastRecord = $this->like('request_number', $prefix, 'after')
                           ->orderBy('id', 'DESC')
                           ->first();

        if ($lastRecord) {
            $lastNumber = (int) substr($lastRecord['request_number'], strrpos($lastRecord['request_number'], '-') + 1);
            $newNumber = str_pad((string)($lastNumber + 1), 4, '0', STR_PAD_LEFT);
        } else {
            $newNumber = '0001';
        }

        return $prefix . $newNumber;
    }

    /**
     * Fetch client service requests with engineer details
     */
    public function getClientRequests(string $clientEmployeeId): array
    {
        $builder = $this->db->table('service_requests sr');
        $builder->select('
            sr.*,
            u.name as engineer_name,
            u.phone as engineer_phone,
            u.email as engineer_email
        ');
        $builder->join('users u', 'u.client_employee_id = sr.assigned_engineer_id', 'left');
        $builder->where('sr.client_employee_id', $clientEmployeeId);
        $builder->orderBy('sr.id', 'DESC');

        return $builder->get()->getResultArray();
    }
}