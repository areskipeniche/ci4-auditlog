<?php

declare(strict_types=1);

use AuditLog\Integrations\Shield\ShieldEventListener;
use CodeIgniter\Events\Events;

Events::on('login', [ShieldEventListener::class, 'login']);
Events::on('logout', [ShieldEventListener::class, 'logout']);
Events::on('failedLogin', [ShieldEventListener::class, 'failedLogin']);
Events::on('register', [ShieldEventListener::class, 'register']);
