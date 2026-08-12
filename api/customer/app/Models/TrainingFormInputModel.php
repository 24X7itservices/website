<?php

namespace App\Models;

use CodeIgniter\Model;

class TrainingFormInputModel extends Model
{
    protected $table = 'training_requests';
    protected $primaryKey = 'id';
    protected $allowedFields = ['training_id','username','user_contact_number','user_email','training_title','request_status','created_at','updated_at'];
    protected $returnType = 'array';
  
    public function getByStatus(string $status)
    {
        return $this->select('*')
                    ->where('is_active', $status)
                    ->findAll();
    }
}