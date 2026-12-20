<?php

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;

return function (App $app) {
    
    // Health check endpoint
    $app->get('/health', function (Request $request, Response $response) {
        $settings = $this->get('settings');
        $data = [
            'status' => 'ok',
            'timestamp' => time(),
            'service' => 'DOTK Admin API',
            'version' => $settings['app']['version'],
        ];
        
        $response->getBody()->write(json_encode($data));
        return $response->withHeader('Content-Type', 'application/json');
    });
    
    // NOTE: the /info route (public, unauthenticated phpinfo()) was removed on
    // 16 Aug 2026. It exposed JWT_SECRET and the DB password to anyone, which
    // let an attacker forge an admin token and reach the authenticated upload
    // endpoints. Do not reinstate it without auth; use `php -i` on the server.

    // API base endpoint
    $app->get('/api', function (Request $request, Response $response) {
        $settings = $this->get('settings');
        $data = [
            'message' => 'DOTK Admin API',
            'version' => $settings['app']['version'],
            'endpoints' => [
                'health' => '/health',
                'auth' => '/api/auth/*',
                'notifications' => '/api/notifications/*',
                'events' => '/api/events/*',
                'tenders' => '/api/tenders/*',
                'officials' => '/api/officials/*',
                'users' => '/api/users/*',
                'public_events' => '/api/public/events',
                'public_tenders' => '/api/public/tenders',
                'public_notifications' => '/api/public/notifications',
            ]
        ];
        
        $response->getBody()->write(json_encode($data));
        return $response->withHeader('Content-Type', 'application/json');
    });
    
    // Root - Login page
    $app->get('/', function (Request $request, Response $response) {
        $view = $this->get('view');
        
        return $view->render($response, 'auth/login.html.twig', [
            'title' => 'Login - DOTK Admin'
        ]);
    });
    
    // Dashboard
    $app->get('/dashboard', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'dashboard.html.twig');
    });
    
    // Users management page (Super Admin only)
    $app->get('/users', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'users/index.html.twig');
    });
    
    // Tenders management page
    $app->get('/tenders', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'tenders/index.html.twig');
    });
    
    // Tenders create page
    $app->get('/tenders/create', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'tenders/create.html.twig', [
            'categories' => \App\Models\Tender::CATEGORIES
        ]);
    });
    
    // Tenders edit page
    $app->get('/tenders/{id}/edit', function (Request $request, Response $response, array $args) {
        $view = $this->get('view');
        return $view->render($response, 'tenders/edit.html.twig', [
            'tenderId' => $args['id'],
            'categories' => \App\Models\Tender::CATEGORIES
        ]);
    });
    
    // Events management page
    $app->get('/events', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'events/index.html.twig');
    });
    
    // Events create page
    $app->get('/events/create', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'events/create.html.twig', [
            'categories' => \App\Models\Event::CATEGORIES
        ]);
    });
    
    // Events edit page
    $app->get('/events/{id}/edit', function (Request $request, Response $response, array $args) {
        $view = $this->get('view');
        return $view->render($response, 'events/edit.html.twig', [
            'eventId' => $args['id'],
            'categories' => \App\Models\Event::CATEGORIES
        ]);
    });
    
    // Notifications management page
    $app->get('/notifications', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'notifications/index.html.twig');
    });

    // Notifications create page
    $app->get('/notifications/create', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'notifications/create.html.twig', [
            'categories' => \App\Models\Notification::CATEGORIES,
            'priorities' => \App\Models\Notification::PRIORITIES
        ]);
    });

    // Notifications edit page
    $app->get('/notifications/{id}/edit', function (Request $request, Response $response, array $args) {
        $view = $this->get('view');
        return $view->render($response, 'notifications/edit.html.twig', [
            'notificationId' => $args['id'],
            'categories' => \App\Models\Notification::CATEGORIES,
            'priorities' => \App\Models\Notification::PRIORITIES
        ]);
    });

    // Properties management pages
    $app->get('/properties', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'properties/index.html.twig', [
            'types' => \App\Models\Property::TYPES,
            'districts' => \App\Models\Property::DISTRICTS,
        ]);
    });

    $app->get('/properties/create', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'properties/create.html.twig', [
            'types' => \App\Models\Property::TYPES,
            'districts' => \App\Models\Property::DISTRICTS,
        ]);
    });

    $app->get('/properties/{id}/edit', function (Request $request, Response $response, array $args) {
        $view = $this->get('view');
        return $view->render($response, 'properties/edit.html.twig', [
            'propertyId' => $args['id'],
            'types' => \App\Models\Property::TYPES,
            'districts' => \App\Models\Property::DISTRICTS,
        ]);
    });

    // Bookings management pages (Admin only via API Bearer auth)
    $app->get('/bookings', function (Request $request, Response $response) {
        $view = $this->get('view');
        return $view->render($response, 'bookings/index.html.twig', [
            'statuses' => \App\Models\Booking::STATUSES,
        ]);
    });

    $app->get('/bookings/{id}', function (Request $request, Response $response, array $args) {
        $view = $this->get('view');
        return $view->render($response, 'bookings/show.html.twig', [
            'bookingId' => $args['id'],
        ]);
    });

    // Booking settings page (Super Admin only; data loaded via SuperAdmin-protected API)
    $app->get('/booking-settings', function (Request $request, Response $response) {
        $authHeader = $request->getHeaderLine('Authorization');
        if ($authHeader !== '') {
            if (!preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
                $response->getBody()->write(json_encode(['error' => 'Invalid authorization format']));
                return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
            }
            try {
                $decoded = $this->get('jwt')->verifyToken($matches[1]);
                $user = \App\Models\User::find($decoded->user_id);
                if (!$user || !$user->isSuperAdmin()) {
                    $response->getBody()->write(json_encode(['error' => 'Forbidden - Super admin access required']));
                    return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
                }
            } catch (\Exception $e) {
                $response->getBody()->write(json_encode(['error' => 'Invalid or expired token']));
                return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
            }
        }

        $view = $this->get('view');
        return $view->render($response, 'booking-settings/index.html.twig', [
            'bounds' => \App\Controllers\BookingSettingsController::BOUNDS,
            'encryptions' => \App\Controllers\BookingSettingsController::ALLOWED_ENCRYPTIONS,
        ]);
    });

    // Auth routes (public)
    $app->group('/api/auth', function ($group) {
        $group->post('/login', 'App\Controllers\AuthController:login');
        $group->post('/logout', 'App\Controllers\AuthController:logout');
        $group->get('/me', 'App\Controllers\AuthController:me')->add('App\Middleware\AuthMiddleware');
    });
    
    // User management routes (Super Admin only)
    $app->group('/api/users', function ($group) {
        $group->get('', 'App\Controllers\UserController:index');
        $group->get('/{id}', 'App\Controllers\UserController:show');
        $group->post('', 'App\Controllers\UserController:store');
        $group->put('/{id}', 'App\Controllers\UserController:update');
        $group->delete('/{id}', 'App\Controllers\UserController:destroy');
    })->add('App\Middleware\SuperAdminMiddleware')->add('App\Middleware\AuthMiddleware');
    
    // Tender management routes (Admin only)
    $app->group('/api/tenders', function ($group) {
        $group->get('', 'App\Controllers\TenderController:index');
        $group->get('/stats', 'App\Controllers\TenderController:stats');
        $group->post('/auto-close', 'App\Controllers\TenderController:autoCloseTenders');
        $group->get('/{id}', 'App\Controllers\TenderController:show');
        $group->post('', 'App\Controllers\TenderController:store');
        $group->put('/{id}', 'App\Controllers\TenderController:update');
        $group->delete('/{id}', 'App\Controllers\TenderController:destroy');
        $group->post('/{id}/documents', 'App\Controllers\TenderController:uploadDocument');
        $group->delete('/{id}/documents/{docId}', 'App\Controllers\TenderController:deleteDocument');
    })->add('App\Middleware\AdminMiddleware')->add('App\Middleware\AuthMiddleware');
    
    // Event management routes (Admin only)
    $app->group('/api/events', function ($group) {
        $group->get('', 'App\Controllers\EventController:index');
        $group->get('/{id}', 'App\Controllers\EventController:show');
        $group->post('', 'App\Controllers\EventController:store');
        $group->put('/{id}', 'App\Controllers\EventController:update');
        $group->delete('/{id}', 'App\Controllers\EventController:destroy');
        $group->post('/upload', 'App\Controllers\EventController:uploadFile');
    })->add('App\Middleware\AdminMiddleware')->add('App\Middleware\AuthMiddleware');
    
    // Notification management routes (Admin only)
    $app->group('/api/notifications', function ($group) {
        $group->get('', 'App\Controllers\NotificationController:index');
        $group->get('/stats', 'App\Controllers\NotificationController:stats');
        $group->get('/{id}', 'App\Controllers\NotificationController:show');
        $group->post('', 'App\Controllers\NotificationController:store');
        $group->put('/{id}', 'App\Controllers\NotificationController:update');
        $group->delete('/{id}', 'App\Controllers\NotificationController:destroy');
        $group->post('/{id}/documents', 'App\Controllers\NotificationController:uploadDocument');
        $group->delete('/{id}/documents/{docId}', 'App\Controllers\NotificationController:deleteDocument');
    })->add('App\Middleware\AdminMiddleware')->add('App\Middleware\AuthMiddleware');

    // Property management routes (Admin only)
    $app->group('/api/properties', function ($group) {
        $group->get('', 'App\Controllers\PropertyController:index');
        $group->get('/stats', 'App\Controllers\PropertyController:stats');
        $group->get('/{id}', 'App\Controllers\PropertyController:show');
        $group->post('', 'App\Controllers\PropertyController:store');
        $group->put('/{id}', 'App\Controllers\PropertyController:update');
        $group->patch('/{id}/status', 'App\Controllers\PropertyController:toggleStatus');
        $group->post('/{id}/toggle-status', 'App\Controllers\PropertyController:toggleStatus');
        $group->delete('/{id}', 'App\Controllers\PropertyController:destroy');
        $group->post('/{id}/images', 'App\Controllers\PropertyController:uploadImage');
        $group->delete('/{id}/images/{imageId}', 'App\Controllers\PropertyController:deleteImage');
        $group->get('/{id}/payment-account', 'App\Controllers\PropertyPaymentAccountController:show');
        $group->get('/{id}/blackouts', 'App\Controllers\PropertyController:listBlackouts');
        $group->post('/{id}/blackouts', 'App\Controllers\PropertyController:storeBlackout');
        $group->put('/{id}/blackouts/{blackoutId}', 'App\Controllers\PropertyController:updateBlackout');
        $group->delete('/{id}/blackouts/{blackoutId}', 'App\Controllers\PropertyController:deleteBlackout');
    })->add('App\Middleware\AdminMiddleware')->add('App\Middleware\AuthMiddleware');

    // Booking settings routes (Super Admin only)
    $app->group('/api/booking-settings', function ($group) {
        $group->get('', 'App\Controllers\BookingSettingsController:index');
        $group->put('', 'App\Controllers\BookingSettingsController:update');
        $group->post('/test-email', 'App\Controllers\BookingSettingsController:sendTestEmail');
    })->add('App\Middleware\SuperAdminMiddleware')->add('App\Middleware\AuthMiddleware');

    // Payment account writes redirect guest payments, so they are super admin only.
    $app->group('/api/properties', function ($group) {
        $group->put('/{id}/payment-account', 'App\Controllers\PropertyPaymentAccountController:update');
        $group->post('/{id}/payment-account/qr', 'App\Controllers\PropertyPaymentAccountController:uploadQr');
    })->add('App\Middleware\SuperAdminMiddleware')->add('App\Middleware\AuthMiddleware');

    // Booking management routes (Admin only)
    $app->group('/api/bookings', function ($group) {
        $group->get('', 'App\Controllers\BookingController:adminIndex');
        $group->get('/stats', 'App\Controllers\BookingController:adminStats');
        $group->get('/{id}', 'App\Controllers\BookingController:adminShow');
        $group->post('/{id}/verify', 'App\Controllers\BookingController:adminVerify');
        $group->post('/{id}/cancel', 'App\Controllers\BookingController:adminCancel');
        $group->get('/{id}/files/{type}', 'App\Controllers\BookingController:adminDownloadFile');
    })->add('App\Middleware\AdminMiddleware')->add('App\Middleware\AuthMiddleware');

    // Public APIs (no auth required)
    $app->get('/api/public/events', 'App\Controllers\EventController:homepage');
    $app->get('/api/public/tenders', 'App\Controllers\TenderController:publicIndex');
    $app->get('/api/public/notifications', 'App\Controllers\NotificationController:publicIndex');

    // Public Booking APIs (no auth required; writes are rate-limited)
    $app->get('/api/public/booking-config', 'App\Controllers\BookingController:publicConfig');
    $app->get('/api/public/properties', 'App\Controllers\BookingController:publicProperties');
    $app->get('/api/public/properties/{id}/availability', 'App\Controllers\BookingController:publicAvailability');
    $app->get('/api/public/properties/{slug}', 'App\Controllers\BookingController:publicProperty');
    $app->post('/api/public/bookings/otp', 'App\Controllers\BookingController:requestOtp');
    $app->post('/api/public/bookings/otp/verify', 'App\Controllers\BookingController:verifyOtp');
    $app->post('/api/public/bookings', 'App\Controllers\BookingController:store');
    $app->post('/api/public/bookings/lookup', 'App\Controllers\BookingController:lookup');
    $app->post('/api/public/bookings/{ref}/proof', 'App\Controllers\BookingController:uploadProof');
};
