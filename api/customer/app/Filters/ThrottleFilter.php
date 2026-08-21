<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

class ThrottleFilter implements FilterInterface
{
    public function before(RequestInterface $request, $params = null)
    {
        $throttler = Services::throttler();

        // Limit to 10 requests per minute per IP address
        if ($throttler->check(md5($request->getIPAddress()), 10, MINUTE) === false) {
            return Services::response()
                ->setStatusCode(429)
                ->setJSON([
                    'status'  => 429,
                    'message' => 'Too many login attempts. Please try again later.'
                ]);
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $params = null)
    {
        // No post-processing required
    }
}