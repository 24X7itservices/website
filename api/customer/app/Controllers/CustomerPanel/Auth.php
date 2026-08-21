<?php

namespace App\Controllers\CustomerPanel;

use App\Controllers\BaseController;
use App\Libraries\CryptoService;
use App\Libraries\SecurityService;
use App\Models\UserModel;
use CodeIgniter\API\ResponseTrait;
use Firebase\JWT\JWT;

class Auth extends BaseController
{
    use ResponseTrait;

    protected CryptoService $crypto;
    protected SecurityService $securityService;

    public function __construct()
    {
        $this->crypto = new CryptoService();
        $this->securityService = new SecurityService();
    }

    protected $helpers = ['crypto'];

    public function login()
    {
        // 1. Decrypt incoming payload
        $json = $this->request->getJSON(true);
        $credentials = decrypt_form_data($json);

        if ($credentials === false) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Security verification failed. Invalid or corrupted payload.'
            ]);
        }

        $email    = $credentials['email'] ?? null;
        $password = $credentials['password'] ?? null;

        if (empty($email) || empty($password)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 400,
                'message' => 'Email and password are required.'
            ]);
        }

        // 2. Fetch User
        $userModel = new UserModel();
        $user = $userModel->getUserByEmail($email);

        if (!$user) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Invalid email or password.'
            ]);
        }

        // 3. Verify Role ('customer' or 'client')
        if (!in_array($user['role'], ['customer', 'client'], true)) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 403,
                'message' => 'Access denied for this user role.'
            ]);
        }

        // 4. Verify Password with Argon2id / Bcrypt & Auto-Rehash Check
        [$isValid, $newHash] = $this->securityService->verifyPassword($password, $user['password']);

        if (!$isValid) {
            return $this->response->setStatusCode(401)->setJSON([
                'status'  => 401,
                'message' => 'Invalid email or password.'
            ]);
        }

        // 5. Update password hash in DB if rehash was needed
        if ($newHash !== null) {
            $userModel->update($user['id'], ['password' => $newHash]);
        }

        // 6. Generate JWT Token
        $secretKey   = env('JWT_SECRET');
        $currentTime = time();
        $expireTime  = $currentTime + (int) env('JWT_TIME_TO_LIVE', 7200);

        $payload = [
            'iss'  => base_url(),
            'aud'  => base_url(),
            'iat'  => $currentTime,
            'nbf'  => $currentTime,
            'exp'  => $expireTime,
            'data' => [
                'userId'    => $user['id'], // 👈 Dynamic User ID (Fixed hardcoded value)
                'email'     => $user['email'],
                'user_name' => $user['name'],
                'role'      => $user['role'],
                'isLoggedIn'=> true
            ]
        ];

        $token = JWT::encode($payload, $secretKey, 'HS256');

        // Remove sensitive fields before returning
        unset($user['password']);

        // 7. Encrypt response data payload
        $encryptedUser = $this->crypto->encrypt(json_encode($user));

        return $this->response->setStatusCode(200)->setJSON([
            'status'  => 200,
            'message' => 'Login successful',
            'token'   => $token,
            'data'    => $encryptedUser
        ]);
    }

    public function encode()
    {
        $data = $this->request->getVar('data');
        $encodedData = $this->crypto->encrypt($data);
        return $this->response->setJSON($encodedData);
    }

    public function decode()
    {
        $data = $this->request->getVar('data');
        $iv   = $this->request->getVar('iv');
        $tag  = $this->request->getVar('tag');

        $decodedData = $this->crypto->decrypt($data, $iv, $tag);
        return $this->response->setJSON(['result' => $decodedData]);
    }
}