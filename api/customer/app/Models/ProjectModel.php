<?php

namespace App\Models;

use CodeIgniter\Model;

class ProjectModel extends Model
{
    protected $table            = 'projects';
    protected $primaryKey       = 'id';
    protected $returnType       = 'array';
    protected $allowedFields    = [
        'project_id',
        'client_employee_id',
        'quotation_reference_number',
        'project_start_date',
        'project_end_date',
        'project_status',
        'roundup'
    ];

    /**
     * Get all projects and their assigned engineer details for a specific client
     */
    public function getProjectsWithEngineers(string $clientEmployeeId): array
    {
        $builder = $this->db->table('projects p');
        $builder->select('
            p.id,
            p.project_id,
            p.client_employee_id AS client_id,
            p.quotation_reference_number,
            p.project_start_date,
            p.project_end_date,
            p.project_status,
            p.created_at,
            pe.client_employee_id AS engineer_id,
            pe.accepted_at AS engineer_assigned_at,
            u.name AS engineer_name,
            u.email AS engineer_email,
            u.phone AS engineer_phone,
            u.role AS engineer_role,
            u.profile_avatar AS engineer_avatar
        ');
        $builder->join('project_employees pe', 'pe.project_id = p.project_id', 'left');
        $builder->join('users u', 'u.client_employee_id = pe.client_employee_id', 'left');
        $builder->where('p.client_employee_id', $clientEmployeeId);
        $builder->orderBy('p.id', 'DESC');

        $results = $builder->get()->getResultArray();

        // Group engineers under their respective project
        $projects = [];
        foreach ($results as $row) {
            $projectId = $row['project_id'];

            if (!isset($projects[$projectId])) {
                $projects[$projectId] = [
                    'id'                         => $row['id'],
                    'project_id'                 => $row['project_id'],
                    'quotation_reference_number' => $row['quotation_reference_number'],
                    'project_start_date'         => $row['project_start_date'],
                    'project_end_date'           => $row['project_end_date'],
                    'project_status'             => $row['project_status'],
                    'created_at'                 => $row['created_at'],
                    'engineers'                  => []
                ];
            }

            if (!empty($row['engineer_id'])) {
                $projects[$projectId]['engineers'][] = [
                    'engineer_id'    => $row['engineer_id'],
                    'name'           => $row['engineer_name'],
                    'email'          => $row['engineer_email'],
                    'phone'          => $row['engineer_phone'],
                    'role'           => $row['engineer_role'],
                    'avatar'         => $row['engineer_avatar'],
                    'accepted_at'    => $row['engineer_assigned_at']
                ];
            }
        }

        return array_values($projects);
    }
}