<?php

namespace App\Controllers\CustomerPanel;
use App\Libraries\CryptoService;
use App\Controllers\BaseController;
use CodeIgniter\API\ResponseTrait;
use App\Models\UserModel;
use App\Models\ContactformModel;
use App\Models\JobsModel;
use App\Models\QuotationrequestModel;
use App\Models\TrainingModel;
use App\Models\TrainingFormInputModel;
use App\Models\JobsFormInputModel;
use App\Libraries\PasswordHash;
use App\Libraries\SecurityService;

class Api extends BaseController
{
    use ResponseTrait;
    protected $var;    // <-- ADD THIS
    protected $crypto;
    protected $helpers = ['crypto'];

    public function __construct(Type $var = null) {
        $this->var = $var;
        $this->crypto = new CryptoService();
    }

    public function getProfile()
    {       
        $userModel = new UserModel();

        $data = $this->request->getVar('userData');
        $iv = $this->request->getVar('iv');
        $tag = $this->request->getVar('tag');
        $decoded_data = $this->crypto->decrypt($data,$iv,$tag);

        $json = $this->request->getJSON(true);
        $decryptedRawText = $this->crypto->decrypt(
            $json['userData'] ?? '',
            $json['iv'] ?? '',
            $json['tag'] ?? ''
        );
        if ($decryptedRawText === false) {
            return $this->response->setStatusCode(400)->setJSON(['error' => 'Decryption or integrity check failed']);
        }
        $userid = json_decode($decryptedRawText, true);

        $userData = $userModel->find(json_decode($userid));
        if ($userData) {
            unset($userData['password']); // Removes the password key from the array
        }

        if(!$userData){
        return $this->response->setJSON([
            'status' => '404',
            'message'=> "User Not Found",
            'data'   => $this->crypto->encrypt(json_encode($userData))
        ]);
        }
        
        return $this->respond([
            'status'   => 200,
            'message' => 'User Successfully Fetched',
            'data' => $this->crypto->encrypt(json_encode($userData))
        ]);
    }

    public function contactformsubmit(){

        $contactformModel = new ContactformModel();

        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);
        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid or corrupted payload.'
            ]);
        }
        
       $name = $credentials['name'] ?? null;
       $email = $credentials['email'] ?? null;
       $subject = $credentials['subject'] ?? null;
       $message = $credentials['message'] ?? null;

       $formdatainsert= [
        'subject' => $subject, 
        'message' => $message, 
        'status' => "pending",
        'name' => $name,
        'email' => $email
       ];

       if ($contactformModel->insert($formdatainsert)) {
            return $this->response->setStatusCode(200)->setJSON([
                'message' => 'Form Submitted Successfully'
            ]);
        }

        // Fallback error if database writing fails
        return $this->response->setJSON([
            'status'  => 'error',
            'message' => 'Failed to save submission. Please try again later.'
        ])->setStatusCode(500);
       
    }

    public function addCustomer()
    {
        $userModel = new UserModel();
        $securityService = new SecurityService();

        // 1. Decrypt incoming request payload
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid or corrupted payload.'
            ]);
        }

        // 2. Extract fields
        $fullName     = $credentials['fullName'] ?? null;
        $email        = $credentials['email'] ?? null;
        $password     = $credentials['password'] ?? null;
        $contact      = $credentials['contact'] ?? null;
        $acceptTerms  = $credentials['acceptTerms'] ?? null;
        $referralCode = $credentials['referralCode'] ?? null;

        // 3. Mandatory field check
        if (empty($email) || empty($password)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Email and password are required.'
            ]);
        }

        // 4. Hash password using Argon2id via SecurityService
        $hashedPassword = $securityService->getPasswordHash($password);

        // 5. Build insert payload
        $formDataInsert = [
            'name'                => $fullName,
            'email'               => $email,
            'phone'               => $contact,
            'password'            => $hashedPassword,
            'role'                => "client",
            'address'             => "",
            'referral_code'       => $referralCode,
            'terms_and_condition' => $acceptTerms
        ];

        // 6. Save customer to database
        if ($userModel->insert($formDataInsert)) {
            return $this->response->setStatusCode(200)->setJSON([
                'status'  => 200,
                'message' => 'Customer Added Successfully'
            ]);
        }

        // Fallback error if database writing fails
        return $this->response->setStatusCode(500)->setJSON([
            'status'  => 500,
            'message' => 'Failed to add Customer. Please try again later.'
        ]);
    }

    public function getJobopening(){

        $careerModel = new JobsModel();


        $open_job_data = $careerModel->getByStatus('Open');
        $job_count = count($open_job_data);

        if($job_count == 0){
            return $this->response->setJSON([
                'status' => '204',
                'data'   => ''
            ])->setStatusCode(204);
        }

        return $this->response->setJSON([
            'status' => '200',
            'data'   => $this->crypto->encrypt(json_encode($open_job_data))
        ])->setStatusCode(200);

    }

    public function addjobsrequest(){
        $model = new JobsFormInputModel();

        $json = $this->request->getJSON(true);

        if (!$json) {
            return $this->fail('Invalid JSON data provided.', 400);
        }

        // Prepare data matching allowedFields
        $data = [
            'job_id'              => $json['job_id'] ?? null,
            'username'            => $json['username'] ?? null,
            'user_contact_number' => $json['user_contact_number'] ?? null,
            'user_email'          => $json['user_email'] ?? null,
            'job_title'           => $json['job_title'] ?? null,
            'request_status'      => $json['request_status'] ?? 'Pending',
        ];

        // Validate required fields
        if (empty($data['username']) || empty($data['user_contact_number']) || empty($data['user_email'])) {
            return $this->fail('Username, contact number, and email are required.', 422);
        }

        // Insert into database
        if ($model->insert($data)) {
            return $this->respondCreated([
                'status'  => true,
                'message' => 'Training request submitted successfully!',
                'id'      => $model->getInsertID()
            ]);
        }

        return $this->fail('Failed to submit training request.', 500);
    }

    public function getTraining(){

        $trainingModel = new TrainingModel();


        $training_data = $trainingModel->getByStatus(1);
        $training_count = count($training_data);

        if($training_count == 0){
            return $this->response->setJSON([
                'status' => '204',
                'data'   => ''
            ])->setStatusCode(204);
        }

        return $this->response->setJSON([
            'status' => '200',
            'data'   => $this->crypto->encrypt(json_encode($training_data))
        ])->setStatusCode(200);

    }

    public function addtrainingrequest(){
        $model = new TrainingFormInputModel();

        $json = $this->request->getJSON(true);

        if (!$json) {
            return $this->fail('Invalid JSON data provided.', 400);
        }

        // Prepare data matching allowedFields
        $data = [
            'training_id'         => $json['training_id'] ?? null,
            'username'            => $json['username'] ?? null,
            'user_contact_number' => $json['user_contact_number'] ?? null,
            'user_email'          => $json['user_email'] ?? null,
            'training_title'      => $json['training_title'] ?? null,
            'request_status'      => $json['request_status'] ?? 'Pending',
        ];

        // Validate required fields
        if (empty($data['username']) || empty($data['user_contact_number']) || empty($data['user_email'])) {
            return $this->fail('Username, contact number, and email are required.', 422);
        }

        // Insert into database
        if ($model->insert($data)) {
            return $this->respondCreated([
                'status'  => true,
                'message' => 'Training request submitted successfully!',
                'id'      => $model->getInsertID()
            ]);
        }

        return $this->fail('Failed to submit training request.', 500);
    }

    public function quotationRequestsubmit(){

        $quotationForm = new QuotationrequestModel();

        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);
        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid or corrupted payload.'
            ]);
        }
        
       $full_name = $credentials['fullname'] ?? null;
       $email = $credentials['email'] ?? null;
       $phone = $credentials['phoneNumber'] ?? null;
       $service_type = $credentials['service'] ?? null;
       $installation_address = $credentials['address'] ?? null;
       $description = $credentials['requirement'];

       $formdatainsert= [ 
        'full_name' => $full_name, 
        'email' => $email,
        'phone' => $phone,
        'service_type' => $service_type,
        'installation_address' => $installation_address,
        'description' => $description
       ];

       if ($quotationForm->insert($formdatainsert)) {
            return $this->response->setStatusCode(200)->setJSON([
                'message' => 'Form Submitted Successfully'
            ]);
        }

        // Fallback error if database writing fails
        return $this->response->setJSON([
            'status'  => 'error',
            'message' => 'Failed to save submission. Please try again later.'
        ])->setStatusCode(500);
       
    }
}