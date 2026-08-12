<?php

namespace App\Models;

use CodeIgniter\Model;

class JobsFormInputModel extends Model
{
    protected $table = 'job_requests';
    protected $primaryKey = 'id';
    protected $allowedFields = ['id','job_id','job_title','username','user_contact_number','user_email','resume_path','request_status','created_at','updated_at',];
    protected $returnType = 'array';
      
}