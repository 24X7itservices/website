<?php

namespace App\Controllers;

use App\Models\ProjectModel;
use CodeIgniter\RESTful\ResourceController;

class PublicController extends ResourceController
{
    public function getProjects()
    {
        try {
            $projectModel = new ProjectModel();
            $projects = $projectModel->getPublicPortfolioProjects();

            return $this->respond([
                'status' => true,
                'data'   => $projects
            ], 200);
        } catch (\Throwable $e) {
            return $this->failServerError('Unable to fetch projects.');
        }
    }
}