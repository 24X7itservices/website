<?php

namespace App\Models;

use CodeIgniter\Model;

class TrainingModel extends Model
{
    protected $table = 'trainings';
    protected $primaryKey = 'id';
    protected $allowedFields = ['training_id','training_title','training_description','image','instructor_name','duration','mode','start_date','is_active','created_at','updated_at'];
    protected $returnType = 'array';


  
    public function getByStatus(string $status)
    {
        return $this->select('*')
                    ->where('is_active', $status)
                    ->findAll();
    }
}