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
     * Get public portfolio projects formatted for the Angular pages.
     * Pass $limit = 12 for Home page, or $limit = null to fetch all projects.
     */
    public function getPublicPortfolioProjects(?int $limit = 12): array
    {
        $completedStatuses = ['completed', 'complete', 'done', 'closed'];
        $excludedStatuses  = ['cancelled', 'rejected'];
        $defaultLogo       = 'https://24x7itservices.com/img/logo.png';

        if ($limit === null) {
            $rows = $this->db->table('projects p')
                ->select('
                    p.id,
                    p.project_id,
                    p.quotation_reference_number,
                    p.project_start_date,
                    p.project_end_date,
                    p.project_status,
                    p.created_at,
                    q.quotation_for
                ')
                ->join('quotations q', 'q.quotation_reference_number = p.quotation_reference_number', 'left')
                ->whereNotIn('LOWER(p.project_status)', $excludedStatuses)
                ->orderBy('p.id', 'DESC')
                ->get()
                ->getResultArray();
        } else {
            $completedRows = $this->db->table('projects p')
                ->select('
                    p.id,
                    p.project_id,
                    p.quotation_reference_number,
                    p.project_start_date,
                    p.project_end_date,
                    p.project_status,
                    p.created_at,
                    q.quotation_for
                ')
                ->join('quotations q', 'q.quotation_reference_number = p.quotation_reference_number', 'left')
                ->whereIn('LOWER(p.project_status)', $completedStatuses)
                ->orderBy('p.id', 'DESC')
                ->limit($limit)
                ->get()
                ->getResultArray();

            $ongoingRows = $this->db->table('projects p')
                ->select('
                    p.id,
                    p.project_id,
                    p.quotation_reference_number,
                    p.project_start_date,
                    p.project_end_date,
                    p.project_status,
                    p.created_at,
                    q.quotation_for
                ')
                ->join('quotations q', 'q.quotation_reference_number = p.quotation_reference_number', 'left')
                ->whereNotIn('LOWER(p.project_status)', array_merge($completedStatuses, $excludedStatuses))
                ->orderBy('p.id', 'DESC')
                ->limit($limit)
                ->get()
                ->getResultArray();

            $rows = array_merge($completedRows, $ongoingRows);
            usort($rows, static fn(array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
        }

        if (empty($rows)) {
            return [];
        }

        // Batch-fetch all images for the selected projects (thumbnail first)
        $projectIds = array_unique(array_column($rows, 'project_id'));
        $imageRows = $this->db->table('project_images')
            ->select('project_id, image_path, is_thumbnail')
            ->whereIn('project_id', $projectIds)
            ->orderBy('is_thumbnail', 'DESC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $imagesByProject = [];
        foreach ($imageRows as $imgRow) {
            $pid = $imgRow['project_id'];
            $rawPath = trim((string) ($imgRow['image_path'] ?? ''));
            if ($rawPath === '') {
                continue;
            }

            $resolvedUrl = preg_match('#^https?://#i', $rawPath)
                ? $rawPath
                : rtrim(base_url(), '/') . '/' . ltrim($rawPath, '/');

            $imagesByProject[$pid][] = $resolvedUrl;
        }

        $portfolio = [];
        foreach ($rows as $row) {
            $pid = $row['project_id'];
            $status = strtolower(trim($row['project_status'] ?? ''));
            $category = in_array($status, $completedStatuses, true)
                ? 'completed_project'
                : 'ongoing_project';

            $projectTitle = !empty(trim((string) ($row['quotation_for'] ?? '')))
                ? trim($row['quotation_for'])
                : 'Project #' . $pid;

            $projectImages = $imagesByProject[$pid] ?? [];
            $thumbnailUrl  = !empty($projectImages) ? $projectImages[0] : $defaultLogo;

            $portfolio[] = [
                'id'          => (int) $row['id'],
                'name'        => $projectTitle,
                'category'    => $category,
                'image'       => $thumbnailUrl,
                'images'      => $projectImages, // Empty array if no images uploaded
                'description' => !empty($row['quotation_reference_number'])
                    ? 'Project #' . $pid . ' • Ref: ' . $row['quotation_reference_number']
                    : 'Project #' . $pid . ' • IT Infrastructure & Security',
                'url'         => '/project/' . $pid,
            ];
        }

        return $portfolio;
    }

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
            q.quotation_for,
            pe.client_employee_id AS engineer_id,
            pe.accepted_at AS engineer_assigned_at,
            u.name AS engineer_name,
            u.email AS engineer_email,
            u.phone AS engineer_phone,
            u.role AS engineer_role,
            u.profile_avatar AS engineer_avatar
        ');
        $builder->join('quotations q', 'q.quotation_reference_number = p.quotation_reference_number', 'left');
        $builder->join('project_employees pe', 'pe.project_id = p.project_id', 'left');
        $builder->join('users u', 'u.client_employee_id = pe.client_employee_id', 'left');
        $builder->where('p.client_employee_id', $clientEmployeeId);
        $builder->orderBy('p.id', 'DESC');

        $results = $builder->get()->getResultArray();

        $projects = [];
        foreach ($results as $row) {
            $projectId = $row['project_id'];

            if (!isset($projects[$projectId])) {
                $projects[$projectId] = [
                    'id'                         => $row['id'],
                    'project_id'                 => $row['project_id'],
                    'quotation_reference_number' => $row['quotation_reference_number'],
                    'quotation_for'              => $row['quotation_for'],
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