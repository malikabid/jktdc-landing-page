<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Slim\Views\Twig;
use Psr\Container\ContainerInterface;

return function (ContainerInterface $container) {
    $settings = $container->get('settings');
    
    // Database (Eloquent ORM)
    $container->set('db', function () use ($settings) {
        $capsule = new Capsule;
        $capsule->addConnection($settings['db']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        return $capsule;
    });
    
    // Logger
    $container->set('logger', function () use ($settings) {
        $logger = new Logger($settings['logger']['name']);
        $logger->pushHandler(new StreamHandler(
            $settings['logger']['path'],
            $settings['logger']['level']
        ));
        return $logger;
    });
    
    // Twig Views
    $container->set('view', function () use ($settings) {
        $twig = Twig::create($settings['twig']['path'], [
            'cache' => $settings['twig']['cache']
        ]);
        
        // Add global variables
        $twig->getEnvironment()->addGlobal('app_version', $settings['app']['version']);
        $twig->getEnvironment()->addGlobal('app_name', $settings['app']['name']);
        
        return $twig;
    });
    
    // JWT Service (will be implemented later)
    $container->set('jwt', function () use ($settings) {
        return new \App\Services\JwtService($settings['jwt']);
    });
    
    // 2FA Service (will be implemented later)
    $container->set('twoFactor', function () use ($settings) {
        return new \RobThree\Auth\TwoFactorAuth($settings['twoFactor']['issuer']);
    });

    // Booking module foundation services
    $container->set(\App\Services\SettingsCrypto::class, function () use ($settings) {
        return new \App\Services\SettingsCrypto($settings['app']['settings_key'] ?? '');
    });

    $container->set(\App\Services\RateLimiter::class, function () use ($container) {
        $capsule = $container->get('db');
        return new \App\Services\RateLimiter($capsule->getConnection());
    });

    $container->set(\App\Services\PrivateStorage::class, function () {
        return new \App\Services\PrivateStorage();
    });

    $container->set(\App\Services\Mailer::class, function () use ($container, $settings) {
        $container->get('db');
        return new \App\Services\Mailer(
            $container->get(\App\Services\SettingsCrypto::class),
            $container->get('logger'),
            $container->get('view'),
            $settings['app']['env'] ?? 'production'
        );
    });

    $container->set(\App\Services\NotificationChannel::class, function () use ($container) {
        return $container->get(\App\Services\Mailer::class);
    });

    $container->set(\App\Controllers\PropertyController::class, function () use ($container, $settings) {
        $container->get('db');
        $basePath = ($settings['app']['base_path'] ?? '') ?: dirname(__DIR__, 2);
        return new \App\Controllers\PropertyController(
            $basePath,
            $container->get(\App\Services\PrivateStorage::class)
        );
    });

    $container->set(\App\Controllers\PropertyPaymentAccountController::class, function () use ($container, $settings) {
        $basePath = ($settings['app']['base_path'] ?? '') ?: dirname(__DIR__, 2);
        return new \App\Controllers\PropertyPaymentAccountController(
            $basePath,
            $container->get(\App\Services\SettingsCrypto::class),
            $container->get(\App\Services\PrivateStorage::class)
        );
    });

    $container->set(\App\Controllers\BookingSettingsController::class, function () use ($container) {
        $capsule = $container->get('db');
        return new \App\Controllers\BookingSettingsController(
            $container->get(\App\Services\SettingsCrypto::class),
            $container->get(\App\Services\Mailer::class),
            $capsule->getConnection(),
            $container->get(\App\Services\RateLimiter::class)
        );
    });

    $container->set(\App\Services\AvailabilityService::class, function () {
        return new \App\Services\AvailabilityService();
    });

    $container->set(\App\Services\BookingStatusService::class, function () use ($container) {
        $capsule = $container->get('db');
        return new \App\Services\BookingStatusService($capsule->getConnection());
    });

    $container->set(\App\Controllers\BookingController::class, function () use ($container) {
        $capsule = $container->get('db');
        return new \App\Controllers\BookingController(
            $container->get(\App\Services\AvailabilityService::class),
            $container->get(\App\Services\BookingStatusService::class),
            $container->get(\App\Services\RateLimiter::class),
            $container->get(\App\Services\PrivateStorage::class),
            $container->get(\App\Services\SettingsCrypto::class),
            $container->get(\App\Services\Mailer::class),
            $container->get('logger'),
            $capsule->getConnection()
        );
    });
};
