<?php

declare(strict_types=1);

use FireflyIII\Events\Security\System\NewUserRegistered;
use FireflyIII\Notifications\Notifiables\OwnerNotifiable;
use FireflyIII\Repositories\User\UserRepositoryInterface;
use FireflyIII\Repositories\UserGroup\UserGroupRepositoryInterface;
use Illuminate\Contracts\Console\Kernel;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (!$app->environment('testing') || config('database.connections.pgsql.database') !== 'financial') {
    exit(1);
}
set_exception_handler(static function (Throwable $e): never {
    fwrite(fopen('php://stderr', 'w'), $e->getMessage().' at '.$e->getFile().':'.$e->getLine());
    exit(1);
});
$user = app(UserRepositoryInterface::class)->store(['email' => bin2hex(random_bytes(8)).'@example.org']);
event(new NewUserRegistered(new OwnerNotifiable(), $user));
$user->refresh();
auth()->setUser($user);
$groups = app(UserGroupRepositoryInterface::class);
$groups->setUser($user);
$groups->update($user->userGroup, ['title' => 'Household '.$user->id, 'primary_currency_code' => 'USD']);
echo json_encode([$user->userGroup->id, $user->createToken('test')->accessToken], JSON_THROW_ON_ERROR);
