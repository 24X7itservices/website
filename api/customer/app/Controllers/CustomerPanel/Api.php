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
use App\Models\QuotationModel;
use App\Models\JobsFormInputModel;
use App\Models\BillModel;
use App\Models\ServiceRequestModel;
use App\Models\GrievanceModel;
use App\Libraries\PasswordHash;
use App\Libraries\SecurityService;
use App\Models\ProjectModel;

class Api extends BaseController
{
    use ResponseTrait;

    protected $var;
    protected $crypto;
    protected $helpers = ['crypto'];

    public function __construct(Type $var = null)
    {
        $this->var = $var;
        $this->crypto = new CryptoService();
    }

    // --- Private Notification Utilities ---

    private function getNumericUserId(string $clientEmployeeId): ?int
    {
        $db = \Config\Database::connect();
        $user = $db->table('users')
                   ->select('id')
                   ->where('client_employee_id', $clientEmployeeId)
                   ->get()
                   ->getRowArray();

        return $user ? (int) $user['id'] : null;
    }

    private function createNotification(?int $userId, string $type, string $title, string $message, array $payload = [], string $priority = 'medium', string $channel = 'in_app'): bool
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

    private function notifyAdminsAndEngineer(string $type, string $title, string $message, array $payload, ?string $assignedEngineerCode = null, string $priority = 'medium'): void
    {
        $db = \Config\Database::connect();

        // 1. All Admin Users
        $admins = $db->table('users')
                     ->select('id')
                     ->where('role', 'admin')
                     ->get()
                     ->getResultArray();

        $targetUserIds = array_column($admins, 'id');

        // 2. Assigned Engineer (if specified)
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

        // 3. Dispatch to recipients
        foreach ($targetUserIds as $uId) {
            $this->createNotification((int) $uId, $type, $title, $message, $payload, $priority);
        }
    }

    // --- Customer Authentication & Information ---

    /**
     * POST: customer/getProfile
     */
    public function getProfile()
    {
        // 1. Capture payload from multiple input streams
        $json = $this->request->getJSON(true);
        if (empty($json)) {
            $rawInput = file_get_contents('php://input');
            $json = json_decode($rawInput, true) ?? [];
        }

        // 2. Attempt Decryption
        $credentials = null;
        if (function_exists('decrypt_form_data')) {
            $credentials = decrypt_form_data($json);
        }

        // 3. Fallback to raw JSON if decrypt returns false or null
        if (empty($credentials)) {
            $credentials = $json;
        }

        $client_employee_id = '';
        $userIdInput        = null;

        // 4. Extract client_employee_id and user_id safely
        if (is_string($credentials)) {
            $parsed = json_decode($credentials, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($parsed)) {
                $client_employee_id = trim($parsed['client_employee_id'] ?? '');
                $userIdInput        = $parsed['user_id'] ?? null;
            } else {
                $client_employee_id = trim($credentials);
            }
        } elseif (is_array($credentials)) {
            $client_employee_id = trim($credentials['client_employee_id'] ?? ($credentials['userData'] ?? ''));
            $userIdInput        = $credentials['user_id'] ?? null;
        }

        // 5. Final fallback from direct request variables
        if (empty($client_employee_id) && empty($userIdInput)) {
            $client_employee_id = trim($this->request->getVar('client_employee_id') ?? '');
            $userIdInput        = $this->request->getVar('user_id');
        }

        // 6. Query Database
        $db = \Config\Database::connect();
        $builder = $db->table('users');

        if (!empty($userIdInput) && is_numeric($userIdInput) && (int)$userIdInput > 0) {
            $builder->where('id', (int)$userIdInput);
        } elseif (!empty($client_employee_id)) {
            $builder->where('client_employee_id', $client_employee_id);
        } else {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'User identifier is required.',
                'debug'   => [
                    'received_json' => $json,
                    'credentials'   => $credentials
                ]
            ]);
        }

        $user = $builder->get()->getRowArray();

        if (!$user) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 404,
                'message' => 'User profile not found for identifier: ' . $client_employee_id
            ]);
        }

        unset($user['password']);

        return $this->response->setStatusCode(200)->setJSON([
            'status'  => 200,
            'message' => 'User Successfully Fetched',
            'data'    => $this->crypto->encrypt(json_encode($user))
        ]);
    }

    public function contactformsubmit()
    {
        $contactformModel = new ContactformModel();

        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);
        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid or corrupted payload.'
            ]);
        }
        
        $name    = $credentials['name'] ?? null;
        $email   = $credentials['email'] ?? null;
        $subject = $credentials['subject'] ?? null;
        $message = $credentials['message'] ?? null;

        $formdatainsert = [
            'subject' => $subject, 
            'message' => $message, 
            'status'  => "pending",
            'name'    => $name,
            'email'   => $email
        ];

        if ($contactformModel->insert($formdatainsert)) {
            // Notify Admins
            $this->notifyAdminsAndEngineer(
                'contact_form',
                "New Contact Form Submission",
                "New enquiry received from {$name} ({$email}): {$subject}",
                ['email' => $email, 'subject' => $subject]
            );

            return $this->response->setStatusCode(200)->setJSON([
                'message' => 'Form Submitted Successfully'
            ]);
        }

        return $this->response->setJSON([
            'status'  => 'error',
            'message' => 'Failed to save submission. Please try again later.'
        ])->setStatusCode(500);
    }

    public function addCustomer()
    {
        $userModel = new UserModel();
        $securityService = new SecurityService();

        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid or corrupted payload.'
            ]);
        }

        $fullName     = $credentials['fullName'] ?? null;
        $email        = $credentials['email'] ?? null;
        $password     = $credentials['password'] ?? null;
        $contact      = $credentials['contact'] ?? null;
        $acceptTerms  = $credentials['acceptTerms'] ?? null;
        $referralCode = $credentials['referralCode'] ?? null;

        if (empty($email) || empty($password)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Email and password are required.'
            ]);
        }

        $hashedPassword = $securityService->getPasswordHash($password);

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

        if ($userModel->insert($formDataInsert)) {
            return $this->response->setStatusCode(200)->setJSON([
                'status'  => 200,
                'message' => 'Customer Added Successfully'
            ]);
        }

        return $this->response->setStatusCode(500)->setJSON([
            'status'  => 500,
            'message' => 'Failed to add Customer. Please try again later.'
        ]);
    }

    public function getJobopening()
    {
        $careerModel = new JobsModel();
        $open_job_data = $careerModel->getByStatus('Open');
        $job_count = count($open_job_data);

        if ($job_count == 0) {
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

    public function addjobsrequest()
    {
        $model = new JobsFormInputModel();
        $json = $this->request->getJSON(true);

        if (!$json) {
            return $this->fail('Invalid JSON data provided.', 400);
        }

        $data = [
            'job_id'              => $json['job_id'] ?? null,
            'username'            => $json['username'] ?? null,
            'user_contact_number' => $json['user_contact_number'] ?? null,
            'user_email'          => $json['user_email'] ?? null,
            'job_title'           => $json['job_title'] ?? null,
            'request_status'      => $json['request_status'] ?? 'Pending',
        ];

        if (empty($data['username']) || empty($data['user_contact_number']) || empty($data['user_email'])) {
            return $this->fail('Username, contact number, and email are required.', 422);
        }

        if ($model->insert($data)) {
            return $this->respondCreated([
                'status'  => true,
                'message' => 'Job application submitted successfully!',
                'id'      => $model->getInsertID()
            ]);
        }

        return $this->fail('Failed to submit application.', 500);
    }

    public function getTraining()
    {
        $trainingModel = new TrainingModel();
        $training_data = $trainingModel->getByStatus(1);
        $training_count = count($training_data);

        if ($training_count == 0) {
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

    public function addtrainingrequest()
    {
        $model = new TrainingFormInputModel();
        $json = $this->request->getJSON(true);

        if (!$json) {
            return $this->fail('Invalid JSON data provided.', 400);
        }

        $data = [
            'training_id'         => $json['training_id'] ?? null,
            'username'            => $json['username'] ?? null,
            'user_contact_number' => $json['user_contact_number'] ?? null,
            'user_email'          => $json['user_email'] ?? null,
            'training_title'      => $json['training_title'] ?? null,
            'request_status'      => $json['request_status'] ?? 'Pending',
        ];

        if (empty($data['username']) || empty($data['user_contact_number']) || empty($data['user_email'])) {
            return $this->fail('Username, contact number, and email are required.', 422);
        }

        if ($model->insert($data)) {
            return $this->respondCreated([
                'status'  => true,
                'message' => 'Training request submitted successfully!',
                'id'      => $model->getInsertID()
            ]);
        }

        return $this->fail('Failed to submit training request.', 500);
    }

    public function quotationRequestsubmit()
    {
        $quotationForm = new QuotationrequestModel();
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid or corrupted payload.'
            ]);
        }
        
        $full_name            = $credentials['fullname'] ?? null;
        $email                = $credentials['email'] ?? null;
        $phone                = $credentials['phoneNumber'] ?? null;
        $service_type         = $credentials['service'] ?? null;
        $installation_address = $credentials['address'] ?? null;
        $description          = $credentials['requirement'];

        $formdatainsert = [ 
            'full_name'            => $full_name, 
            'email'                => $email,
            'phone'                => $phone,
            'service_type'         => $service_type,
            'installation_address' => $installation_address,
            'description'          => $description
        ];

        if ($quotationForm->insert($formdatainsert)) {
            $this->notifyAdminsAndEngineer(
                'quotation_request',
                "New Quotation Request",
                "Quotation requested by {$full_name} for {$service_type}.",
                ['email' => $email, 'service_type' => $service_type]
            );

            return $this->response->setStatusCode(200)->setJSON([
                'message' => 'Form Submitted Successfully'
            ]);
        }

        return $this->response->setJSON([
            'status'  => 'error',
            'message' => 'Failed to save submission. Please try again later.'
        ])->setStatusCode(500);
    }

    public function getQuotationDataByEmployee()
    {
        $quotationModel = new QuotationModel();
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid or corrupted payload.'
            ]);
        }

        $client_employee_id = $credentials['client_employee_id'] ?? null;

        if (empty($client_employee_id)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Missing required parameter: client_employee_id'
            ]);
        }

        try {
            $quotations = $quotationModel->getQuotationsWithItemsByEmployee($client_employee_id);

            return $this->response->setStatusCode(200)->setJSON([
                'status'  => 200,
                'message' => 'Quotations fetched successfully',
                'data'    => $this->crypto->encrypt(json_encode($quotations))
            ]);
        } catch (\Throwable $e) {
            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 'error',
                'message' => 'Failed to fetch quotations. Please try again later.'
            ]);
        }
    }

    public function getCompletedBillsByEmployee()
    {
        $billModel = new BillModel();
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid or corrupted payload.'
            ]);
        }

        $client_employee_id = $credentials['client_employee_id'] ?? null;

        if (empty($client_employee_id)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Missing required parameter: client_employee_id'
            ]);
        }

        try {
            $bills = $billModel->getCompletedProjectBills($client_employee_id);

            return $this->response->setStatusCode(200)->setJSON([
                'status'  => 200,
                'message' => 'Completed project bills fetched successfully',
                'data'    => $this->crypto->encrypt(json_encode($bills))
            ]);
        } catch (\Throwable $e) {
            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 'error',
                'message' => 'Failed to fetch bills. Please try again later.'
            ]);
        }
    }

    public function getClientProjectsWithEngineers()
    {
        $projectModel = new ProjectModel();
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid payload.'
            ]);
        }

        $client_employee_id = $credentials['client_employee_id'] ?? null;

        if (empty($client_employee_id)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Client Employee ID is required.'
            ]);
        }

        try {
            $projects = $projectModel->getProjectsWithEngineers($client_employee_id);

            return $this->response->setStatusCode(200)->setJSON([
                'status'  => 200,
                'message' => 'Projects and engineers fetched successfully.',
                'data'    => $this->crypto->encrypt(json_encode($projects))
            ]);
        } catch (\Throwable $e) {
            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 500,
                'message' => 'An error occurred while fetching project details.'
            ]);
        }
    }

    // --- Grievance Management ---

    public function getGrievances()
    {
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid payload.'
            ]);
        }

        $client_employee_id = trim($credentials['client_employee_id'] ?? '');

        if (empty($client_employee_id)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Client Employee ID is required.'
            ]);
        }

        try {
            $grievanceModel = new GrievanceModel();
            $grievances = $grievanceModel->getClientGrievances($client_employee_id);

            return $this->response->setStatusCode(200)->setJSON([
                'status'  => 200,
                'message' => 'Grievances retrieved successfully.',
                'data'    => $grievances
            ]);
        } catch (\Throwable $e) {
            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 500,
                'message' => 'Failed to fetch grievances: ' . $e->getMessage()
            ]);
        }
    }

    public function createGrievance()
    {
        $client_employee_id = trim($this->request->getPost('client_employee_id') ?? '');
        $subject            = trim($this->request->getPost('subject') ?? '');
        $description        = trim($this->request->getPost('description') ?? '');
        $category           = trim($this->request->getPost('category') ?? 'Technical Issue');
        $priority           = trim($this->request->getPost('priority') ?? 'Medium');
        $project_id         = trim($this->request->getPost('project_id') ?? '') ?: null;

        if (empty($client_employee_id) || empty($subject) || empty($description)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Client ID, subject, and description are required.'
            ]);
        }

        $db = \Config\Database::connect();
        $db->transStart();

        try {
            $grievanceModel = new GrievanceModel();
            $ticketNumber   = $grievanceModel->generateTicketNumber();

            $insertData = [
                'ticket_number'      => $ticketNumber,
                'client_employee_id' => $client_employee_id,
                'project_id'         => $project_id,
                'category'           => $category,
                'subject'            => $subject,
                'description'        => $description,
                'priority'           => $priority,
                'status'             => 'Open'
            ];

            $grievanceId = $grievanceModel->insert($insertData, true);

            // Optional Attachments
            $files = $this->request->getFiles();
            if (isset($files['attachments'])) {
                $uploadPath = FCPATH . 'uploads/grievances/';
                if (!is_dir($uploadPath)) {
                    mkdir($uploadPath, 0777, true);
                }

                $attachmentList = is_array($files['attachments']) ? $files['attachments'] : [$files['attachments']];
                $config = config('App');
                $baseURL = $config->baseURL;

                foreach ($attachmentList as $file) {
                    if ($file->isValid() && !$file->hasMoved()) {
                        $originalName = $file->getClientName();
                        $newName      = $file->getRandomName();
                        $file->move($uploadPath, $newName);

                        $db->table('grievance_attachments')->insert([
                            'grievance_id' => $grievanceId,
                            'file_name'    => $originalName,
                            'file_path'    => $baseURL . '/uploads/grievances/' . $newName,
                            'file_type'    => $file->getClientMimeType(),
                            'file_size'    => $file->getSize(),
                            'uploaded_by'  => $client_employee_id
                        ]);
                    }
                }
            }

            // 1. Notification: Customer Confirmation
            $customerUid = $this->getNumericUserId($client_employee_id);
            if ($customerUid) {
                $this->createNotification(
                    $customerUid,
                    'grievance',
                    "Grievance Ticket Raised",
                    "Your ticket {$ticketNumber} ({$subject}) has been logged and assigned for review.",
                    ['ticket_id' => $grievanceId, 'ticket_number' => $ticketNumber, 'url' => '/complain'],
                    strtolower($priority)
                );
            }

            // 2. Notification: Admins
            $this->notifyAdminsAndEngineer(
                'grievance',
                "New Grievance: {$ticketNumber}",
                "Client {$client_employee_id} submitted ticket: '{$subject}' [{$priority} Priority].",
                ['ticket_id' => $grievanceId, 'ticket_number' => $ticketNumber, 'url' => '/admin/grievance'],
                null,
                strtolower($priority)
            );

            $db->transComplete();

            if ($db->transStatus() === false) {
                return $this->response->setStatusCode(500)->setJSON([
                    'status'  => 500,
                    'message' => 'Failed to record grievance ticket.'
                ]);
            }

            return $this->response->setStatusCode(200)->setJSON([
                'status'        => 200,
                'message'       => 'Grievance ticket created successfully.',
                'ticket_number' => $ticketNumber
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();
            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 500,
                'message' => 'An error occurred: ' . $e->getMessage()
            ]);
        }
    }

    public function getGrievanceDetails()
    {
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);
        $grievance_id = $credentials['grievance_id'] ?? null;

        if (!$grievance_id) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Grievance ID is required.'
            ]);
        }

        $db = \Config\Database::connect();

        $grievance = $db->table('grievances g')
            ->select('g.*, u.name as engineer_name, u.phone as engineer_phone, u.profile_avatar as engineer_avatar')
            ->join('users u', 'u.client_employee_id = g.assigned_engineer_id', 'left')
            ->where('g.id', $grievance_id)
            ->get()
            ->getRowArray();

        if (!$grievance) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 404,
                'message' => 'Ticket not found.'
            ]);
        }

        $attachments = $db->table('grievance_attachments')
            ->where('grievance_id', $grievance_id)
            ->get()
            ->getResultArray();

        $replies = $db->table('grievance_replies gr')
            ->select('gr.*, u.name as sender_name, u.role as sender_role, u.profile_avatar as sender_avatar')
            ->join('users u', 'u.client_employee_id = gr.sender_id', 'left')
            ->where('gr.grievance_id', $grievance_id)
            ->where('gr.is_internal_note', 0)
            ->orderBy('gr.created_at', 'ASC')
            ->get()
            ->getResultArray();

        return $this->response->setStatusCode(200)->setJSON([
            'status' => 200,
            'data'   => [
                'details'     => $grievance,
                'attachments' => $attachments,
                'replies'     => $replies
            ]
        ]);
    }

    public function replyGrievance()
    {
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        $grievance_id = $credentials['grievance_id'] ?? null;
        $sender_id    = $credentials['client_employee_id'] ?? null;
        $message      = trim($credentials['message'] ?? '');

        if (!$grievance_id || !$sender_id || empty($message)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Missing message content or IDs.'
            ]);
        }

        $db = \Config\Database::connect();
        $db->table('grievance_replies')->insert([
            'grievance_id'     => $grievance_id,
            'sender_id'        => $sender_id,
            'message'          => $message,
            'is_internal_note' => 0
        ]);

        // Fetch ticket details for notification context
        $grievance = $db->table('grievances')->where('id', $grievance_id)->get()->getRowArray();

        if ($grievance) {
            if ($sender_id === $grievance['client_employee_id']) {
                // Client Replied -> Notify Admins and Assigned Engineer
                $this->notifyAdminsAndEngineer(
                    'grievance',
                    "New Reply on {$grievance['ticket_number']}",
                    "Client replied: " . substr($message, 0, 75) . "...",
                    ['ticket_id' => $grievance_id, 'ticket_number' => $grievance['ticket_number'], 'url' => '/admin/grievance'],
                    $grievance['assigned_engineer_id']
                );
            } else {
                // Staff Replied -> Notify Client
                $customerUid = $this->getNumericUserId($grievance['client_employee_id']);
                if ($customerUid) {
                    $this->createNotification(
                        $customerUid,
                        'grievance',
                        "Support Reply: {$grievance['ticket_number']}",
                        "Support staff posted a reply to your complaint.",
                        ['ticket_id' => $grievance_id, 'ticket_number' => $grievance['ticket_number'], 'url' => '/complain']
                    );
                }
            }
        }

        return $this->response->setStatusCode(200)->setJSON([
            'status'  => 200,
            'message' => 'Reply posted successfully.'
        ]);
    }

    // --- Service Requests ---

    public function createServiceRequest()
    {
        $client_employee_id   = trim($this->request->getPost('client_employee_id') ?? '');
        $service_category     = trim($this->request->getPost('service_category') ?? 'Maintenance');
        $service_title        = trim($this->request->getPost('service_title') ?? '');
        $service_description  = trim($this->request->getPost('service_description') ?? '');
        $priority             = trim($this->request->getPost('priority') ?? 'Medium');
        $project_id           = trim($this->request->getPost('project_id') ?? '') ?: null;
        $preferred_date       = trim($this->request->getPost('preferred_date') ?? '') ?: null;
        $preferred_time_slot  = trim($this->request->getPost('preferred_time_slot') ?? '') ?: null;
        $service_location     = trim($this->request->getPost('service_location') ?? '') ?: null;

        if (empty($client_employee_id) || empty($service_title) || empty($service_description)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Client ID, title, and description are required.'
            ]);
        }

        $db = \Config\Database::connect();
        $db->transStart();

        try {
            $model = new ServiceRequestModel();
            $requestNumber = $model->generateRequestNumber();

            $insertData = [
                'request_number'      => $requestNumber,
                'client_employee_id'  => $client_employee_id,
                'project_id'          => $project_id,
                'service_category'    => $service_category,
                'service_title'       => $service_title,
                'service_description' => $service_description,
                'priority'            => $priority,
                'preferred_date'      => $preferred_date,
                'preferred_time_slot' => $preferred_time_slot,
                'service_location'    => $service_location,
                'status'              => 'Pending Review'
            ];

            $requestId = $model->insert($insertData, true);

            // Optional Attachments
            $files = $this->request->getFiles();
            if (isset($files['attachments'])) {
                $uploadPath = FCPATH . 'uploads/service_requests/';
                if (!is_dir($uploadPath)) {
                    mkdir($uploadPath, 0777, true);
                }

                $attachmentList = is_array($files['attachments']) ? $files['attachments'] : [$files['attachments']];
                $config = config('App');
                $baseURL = $config->baseURL;

                foreach ($attachmentList as $file) {
                    if ($file->isValid() && !$file->hasMoved()) {
                        $originalName = $file->getClientName();
                        $newName      = $file->getRandomName();
                        $file->move($uploadPath, $newName);

                        $db->table('service_request_attachments')->insert([
                            'request_id'   => $requestId,
                            'file_name'    => $originalName,
                            'file_path'    => $baseURL . '/uploads/service_requests/' . $newName,
                            'file_type'    => $file->getClientMimeType(),
                            'file_size'    => $file->getSize(),
                            'uploaded_by'  => $client_employee_id
                        ]);
                    }
                }
            }

            // 1. Notification: Customer Confirmation
            $customerUid = $this->getNumericUserId($client_employee_id);
            if ($customerUid) {
                $this->createNotification(
                    $customerUid,
                    'service_request',
                    "Service Request Submitted",
                    "Your request {$requestNumber} ({$service_title}) has been received and is pending assessment.",
                    ['request_id' => $requestId, 'request_number' => $requestNumber, 'url' => '/service-requests'],
                    strtolower($priority)
                );
            }

            // 2. Notification: Admins & Assigned Engineers
            $this->notifyAdminsAndEngineer(
                'service_request',
                "New Service Request: {$requestNumber}",
                "Client {$client_employee_id} submitted request: '{$service_title}' ({$service_category}).",
                ['request_id' => $requestId, 'request_number' => $requestNumber, 'url' => '/admin/service-requests'],
                null,
                strtolower($priority)
            );

            $db->transComplete();

            if ($db->transStatus() === false) {
                return $this->response->setStatusCode(500)->setJSON([
                    'status'  => 500,
                    'message' => 'Database transaction failed.'
                ]);
            }

            return $this->response->setStatusCode(200)->setJSON([
                'status'         => 200,
                'message'        => 'Service request created successfully.',
                'request_number' => $requestNumber
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();
            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 500,
                'message' => 'An error occurred: ' . $e->getMessage()
            ]);
        }
    }

    public function getServiceRequests()
    {
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);
        $client_employee_id = trim($credentials['client_employee_id'] ?? '');

        if (empty($client_employee_id)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Client ID is required.'
            ]);
        }

        try {
            $model = new ServiceRequestModel();
            $requests = $model->getClientRequests($client_employee_id);

            return $this->response->setStatusCode(200)->setJSON([
                'status' => 200,
                'data'   => $requests
            ]);
        } catch (\Throwable $e) {
            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 500,
                'message' => 'Failed to fetch requests: ' . $e->getMessage()
            ]);
        }
    }

    public function getServiceRequestDetails()
    {
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);
        $request_id = $credentials['request_id'] ?? null;

        if (!$request_id) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Request ID is required.'
            ]);
        }

        $db = \Config\Database::connect();

        $request = $db->table('service_requests sr')
            ->select('sr.*, u.name as engineer_name, u.phone as engineer_phone, u.profile_avatar as engineer_avatar')
            ->join('users u', 'u.client_employee_id = sr.assigned_engineer_id', 'left')
            ->where('sr.id', $request_id)
            ->get()
            ->getRowArray();

        if (!$request) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 404,
                'message' => 'Service request not found.'
            ]);
        }

        $attachments = $db->table('service_request_attachments')
            ->where('request_id', $request_id)
            ->get()
            ->getResultArray();

        $notes = $db->table('service_request_notes srn')
            ->select('srn.*, u.name as sender_name, u.role as sender_role, u.profile_avatar as sender_avatar')
            ->join('users u', 'u.client_employee_id = srn.sender_id', 'left')
            ->where('srn.request_id', $request_id)
            ->where('srn.is_internal_note', 0)
            ->orderBy('srn.created_at', 'ASC')
            ->get()
            ->getResultArray();

        return $this->response->setStatusCode(200)->setJSON([
            'status' => 200,
            'data'   => [
                'details'     => $request,
                'attachments' => $attachments,
                'notes'       => $notes
            ]
        ]);
    }

    public function addServiceRequestNote()
    {
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        $request_id = $credentials['request_id'] ?? null;
        $sender_id  = $credentials['client_employee_id'] ?? null;
        $message    = trim($credentials['message'] ?? '');

        if (!$request_id || !$sender_id || empty($message)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Request ID, Sender ID, and message are required.'
            ]);
        }

        $db = \Config\Database::connect();
        $db->table('service_request_notes')->insert([
            'request_id'       => $request_id,
            'sender_id'        => $sender_id,
            'message'          => $message,
            'is_internal_note' => 0
        ]);

        $request = $db->table('service_requests')->where('id', $request_id)->get()->getRowArray();

        if ($request) {
            if ($sender_id === $request['client_employee_id']) {
                // Client posted a note -> Notify Admins & Engineer
                $this->notifyAdminsAndEngineer(
                    'service_request',
                    "New Note on {$request['request_number']}",
                    "Client posted an update: " . substr($message, 0, 75) . "...",
                    ['request_id' => $request_id, 'request_number' => $request['request_number'], 'url' => '/admin/service-requests'],
                    $request['assigned_engineer_id']
                );
            } else {
                // Staff posted a note -> Notify Client
                $customerUid = $this->getNumericUserId($request['client_employee_id']);
                if ($customerUid) {
                    $this->createNotification(
                        $customerUid,
                        'service_request',
                        "New Note: {$request['request_number']}",
                        "Support team posted an update to your service request.",
                        ['request_id' => $request_id, 'request_number' => $request['request_number'], 'url' => '/service-requests']
                    );
                }
            }
        }

        return $this->response->setStatusCode(200)->setJSON([
            'status'  => 200,
            'message' => 'Note added successfully.'
        ]);
    }

    public function getNotifications()
    {
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        $client_employee_id = trim($credentials['client_employee_id'] ?? '');
        $userIdInput = $credentials['user_id'] ?? null;

        $db = \Config\Database::connect();
        $targetUserId = null;

        // 1. Resolve numeric ID (Should resolve CLI0008 -> 60)
        if (!empty($userIdInput) && is_numeric($userIdInput)) {
            $targetUserId = (int)$userIdInput;
        } elseif (!empty($client_employee_id)) {
            $user = $db->table('users')
                    ->select('id')
                    ->where('client_employee_id', $client_employee_id)
                    ->get()
                    ->getRowArray();
            if ($user) {
                $targetUserId = (int)$user['id'];
            }
        }

        // 2. Query notifications for target user (60) or Broadcast (NULL)
        $builder = $db->table('notifications');
        if ($targetUserId !== null) {
            $builder->where("(user_id = {$targetUserId} OR user_id IS NULL)");
        } else {
            $builder->where('user_id IS NULL');
        }

        $notifications = $builder->orderBy('id', 'DESC')
                                ->limit(20)
                                ->get()
                                ->getResultArray();

        // 3. Count unread
        $countBuilder = $db->table('notifications');
        if ($targetUserId !== null) {
            $countBuilder->where("(user_id = {$targetUserId} OR user_id IS NULL)");
        } else {
            $countBuilder->where('user_id IS NULL');
        }
        $unreadCount = $countBuilder->where('read_at IS NULL')->countAllResults();

        return $this->response->setStatusCode(200)->setJSON([
            'status'       => 200,
            'unread_count' => $unreadCount,
            'data'         => $notifications
        ]);
    }

    /**
     * GET: customer/streamNotifications?client_employee_id=CLI0008
     * Real-time Server-Sent Events (SSE) stream
     */
    public function streamNotifications()
    {
        $client_employee_id = $this->request->getGet('client_employee_id');
        $userId = $client_employee_id ? $this->getNumericUserId($client_employee_id) : null;

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no'); // Prevents Nginx from buffering SSE output

        $db = \Config\Database::connect();
        $lastCheckedId = (int) ($this->request->getGet('last_id') ?? 0);

        // Run stream loop for up to 25 seconds per connection request
        $startTime = time();
        while (time() - $startTime < 25) {
            $builder = $db->table('notifications');
            $builder->groupStart();
            if ($userId) {
                $builder->where('user_id', $userId)->orWhere('user_id IS NULL');
            } else {
                $builder->where('user_id IS NULL');
            }
            $builder->groupEnd();

            if ($lastCheckedId > 0) {
                $builder->where('id >', $lastCheckedId);
            }

            $newItems = $builder->orderBy('id', 'ASC')->get()->getResultArray();

            if (!empty($newItems)) {
                $lastItem = end($newItems);
                $lastCheckedId = (int) $lastItem['id'];

                $unreadCount = $db->table('notifications')
                    ->groupStart()
                        ->where('user_id', $userId)
                        ->orWhere('user_id IS NULL')
                    ->groupEnd()
                    ->where('read_at IS NULL')
                    ->countAllResults();

                echo "data: " . json_encode(['notifications' => $newItems, 'unread_count' => $unreadCount, 'last_id' => $lastCheckedId]) . "\n\n";
                ob_flush();
                flush();
            }

            // Keep-alive heartbeat every 2 seconds
            echo ": heartbeat\n\n";
            ob_flush();
            flush();

            if (connection_aborted()) {
                break;
            }

            sleep(2);
        }
        exit;
    }

    /**
     * POST: customer/markNotificationAsRead
     */
    public function markNotificationAsRead()
    {
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);
        $notification_id = $credentials['notification_id'] ?? null;
        $client_employee_id = $credentials['client_employee_id'] ?? null;

        $db = \Config\Database::connect();
        $userId = $client_employee_id ? $this->getNumericUserId($client_employee_id) : null;

        if ($notification_id) {
            $db->table('notifications')
               ->where('id', $notification_id)
               ->update(['read_at' => date('Y-m-d H:i:s')]);
        } elseif ($userId) {
            // Mark all as read
            $db->table('notifications')
               ->where('user_id', $userId)
               ->where('read_at IS NULL')
               ->update(['read_at' => date('Y-m-d H:i:s')]);
        }

        return $this->response->setStatusCode(200)->setJSON([
            'status'  => 200,
            'message' => 'Notification status updated.'
        ]);
    }

    public function updateProfile()
{
    $userModel = new UserModel();

    // 1. Read input from both multipart POST and raw JSON/decrypted payload
    $postData = $this->request->getPost();
    if (empty($postData)) {
        $json = $this->request->getJSON(true) ?? [];
        $decrypted = decrypt_form_data($json);
        $postData = ($decrypted !== false && !empty($decrypted)) ? $decrypted : $json;
    }

    $client_employee_id = trim($postData['client_employee_id'] ?? '');
    $userIdInput        = $postData['user_id'] ?? null;

    if (empty($client_employee_id) && empty($userIdInput)) {
        return $this->response->setStatusCode(400)->setJSON([
            'status'  => 400,
            'message' => 'User identifier is required.'
        ]);
    }

    // 2. Fetch target user
    if (!empty($userIdInput) && is_numeric($userIdInput) && (int)$userIdInput > 0) {
        $user = $userModel->find((int)$userIdInput);
    } else {
        $user = $userModel->where('client_employee_id', $client_employee_id)->first();
    }

    if (!$user) {
        return $this->response->setStatusCode(404)->setJSON([
            'status'  => 404,
            'message' => 'User profile not found.'
        ]);
    }

    // 3. Prepare data (explicit array keys so empty values are allowed)
    $updateData = [
        'name'              => isset($postData['name']) ? trim($postData['name']) : $user['name'],
        'phone'             => isset($postData['phone']) ? trim($postData['phone']) : $user['phone'],
        'organisation_name' => isset($postData['organisation_name']) ? trim($postData['organisation_name']) : $user['organisation_name'],
        'gstin'             => isset($postData['gstin']) ? trim($postData['gstin']) : $user['gstin'],
        'address'           => isset($postData['address']) ? trim($postData['address']) : $user['address'],
        'district'          => isset($postData['district']) ? trim($postData['district']) : $user['district'],
        'state'             => isset($postData['state']) ? trim($postData['state']) : $user['state'],
        'pincode'           => isset($postData['pincode']) ? trim($postData['pincode']) : $user['pincode'],
    ];

    // 4. Handle Avatar File Upload
    $avatarFile = $this->request->getFile('profile_avatar');
    if ($avatarFile && $avatarFile->isValid() && !$avatarFile->hasMoved()) {
        $uploadPath = FCPATH . 'uploads/avatars/';
        if (!is_dir($uploadPath)) {
            mkdir($uploadPath, 0777, true);
        }

        $newName = $avatarFile->getRandomName();
        $avatarFile->move($uploadPath, $newName);

        $config = config('App');
        $baseURL = rtrim($config->baseURL, '/');
        $updateData['profile_avatar'] = $baseURL . '/uploads/avatars/' . $newName;
    }

    // 5. Update user in DB
    if ($userModel->update($user['id'], $updateData)) {
        $updatedUser = $userModel->find($user['id']);
        unset($updatedUser['password']);

        $crypto = new \App\Libraries\CryptoService();
        $encrypted = $crypto->encrypt(json_encode($updatedUser));

        return $this->response->setStatusCode(200)->setJSON([
            'status'  => 200,
            'message' => 'Profile updated successfully.',
            'data'    => $encrypted
        ]);
    }

    return $this->response->setStatusCode(500)->setJSON([
        'status'  => 500,
        'message' => 'Failed to update profile.'
    ]);
}

    /**
     * POST: customer/changePassword
     * Verifies old password and hashes the new password
     */
    public function changePassword()
    {
        $userModel = new UserModel();
        $securityService = new SecurityService();

        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid payload.'
            ]);
        }

        $client_employee_id = trim($credentials['client_employee_id'] ?? '');
        $userIdInput        = $credentials['user_id'] ?? null;
        $currentPassword    = $credentials['current_password'] ?? '';
        $newPassword        = $credentials['new_password'] ?? '';
        $confirmPassword    = $credentials['confirm_password'] ?? '';

        // 1. Validation
        if (empty($currentPassword) || empty($newPassword)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Current password and new password are required.'
            ]);
        }

        if (strlen($newPassword) < 6) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'New password must be at least 6 characters long.'
            ]);
        }

        if (!empty($confirmPassword) && $newPassword !== $confirmPassword) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'New password and confirmation password do not match.'
            ]);
        }

        // 2. Fetch User Record
        if (!empty($userIdInput)) {
            $user = $userModel->find((int)$userIdInput);
        } else {
            $user = $userModel->where('client_employee_id', $client_employee_id)->first();
        }

        if (!$user) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 404,
                'message' => 'User not found.'
            ]);
        }

        // 3. Verify Existing Password
        $isPasswordValid = false;

        // Check using Argon2id SecurityService helper
        if (method_exists($securityService, 'verifyPassword')) {
            $isPasswordValid = $securityService->verifyPassword($currentPassword, $user['password']);
        }

        // Fallback to PHP native password_verify if standard hash
        if (!$isPasswordValid && !empty($user['password'])) {
            $isPasswordValid = password_verify($currentPassword, $user['password']);
        }

        if (!$isPasswordValid) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Incorrect current password entered.'
            ]);
        }

        // 4. Hash New Password
        $hashedNewPassword = $securityService->getPasswordHash($newPassword);

        // 5. Update Database
        if ($userModel->update($user['id'], ['password' => $hashedNewPassword])) {
            
            // Insert Security Notification
            $this->createNotification(
                (int)$user['id'],
                'security',
                'Password Changed',
                'Your account password was successfully updated.',
                ['url' => '/profile'],
                'high'
            );

            return $this->response->setStatusCode(200)->setJSON([
                'status'  => 200,
                'message' => 'Password updated successfully.'
            ]);
        }

        return $this->response->setStatusCode(500)->setJSON([
            'status'  => 500,
            'message' => 'Failed to update password. Please try again.'
        ]);
    }

    public function getUserProfile()
    {
        $json = $this->request->getJSON(true) ?? [];
        $credentials = decrypt_form_data($json);

        // Fallback if decrypt_form_data returns false or directly pass data
        if ($credentials === false || empty($credentials)) {
            // Check if unencrypted identifier was provided directly
            $credentials = $json;
        }

        $client_employee_id = '';
        $userIdInput = null;

        if (is_string($credentials)) {
            $parsed = json_decode($credentials, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($parsed)) {
                $client_employee_id = trim($parsed['client_employee_id'] ?? '');
                $userIdInput        = $parsed['user_id'] ?? null;
            } else {
                $client_employee_id = trim($credentials);
            }
        } elseif (is_array($credentials)) {
            $client_employee_id = trim($credentials['client_employee_id'] ?? '');
            $userIdInput        = $credentials['user_id'] ?? null;
        }

        // Final fallback: check direct POST / GET params
        if (empty($client_employee_id) && empty($userIdInput)) {
            $client_employee_id = trim($this->request->getVar('client_employee_id') ?? '');
            $userIdInput        = $this->request->getVar('user_id');
        }

        $db = \Config\Database::connect();
        $builder = $db->table('users');

        if (!empty($userIdInput) && is_numeric($userIdInput)) {
            $builder->where('id', (int)$userIdInput);
        } elseif (!empty($client_employee_id)) {
            $builder->where('client_employee_id', $client_employee_id);
        } else {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'User identifier is required.'
            ]);
        }

        $user = $builder->get()->getRowArray();

        if (!$user) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 404,
                'message' => 'User profile not found.'
            ]);
        }

        unset($user['password']);

        return $this->response->setStatusCode(200)->setJSON([
            'status'  => 200,
            'message' => 'User Successfully Fetched',
            'data'    => $this->crypto->encrypt(json_encode($user))
        ]);
    }

    public function getProjects()
    {
        try {
            $projectModel = new ProjectModel();
            $projects = $projectModel->getPublicPortfolioProjects(12);

            return $this->respond([
                'status' => true,
                'data'   => $projects
            ], 200);
        } catch (\Throwable $e) {
            return $this->failServerError('Unable to fetch projects.');
        }
    }

    public function getAllProjects()
    {
        try {
            $projectModel = new ProjectModel();
            $projects = $projectModel->getPublicPortfolioProjects(null);

            return $this->respond([
                'status' => true,
                'data'   => $projects
            ], 200);
        } catch (\Throwable $e) {
            return $this->failServerError('Unable to fetch all projects.');
        }
    }
}