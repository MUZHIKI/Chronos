<?php

use App\Access\MembersController;
use App\Access\SessionController;
use App\AI\AiController;
use App\Planning\CapacityController;
use App\Planning\TasksController;
use App\Schedule\ScheduleController;
use App\Time\TimeController;
use Illuminate\Support\Facades\Route;

Route::pattern('task', '[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}');
foreach (['change', 'timer', 'entry', 'member', 'proposal'] as $parameter) {
    Route::pattern($parameter, '[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}');
}

Route::get('/', function () {
    $index = public_path('client/index.html');
    abort_unless(is_file($index), 503, 'Соберите клиент Chronos командой npm run build:server.');

    return response()->file($index, ['Content-Type' => 'text/html; charset=UTF-8']);
});

Route::prefix('api/v1')->group(function () {
    Route::get('/csrf', fn () => ['token' => csrf_token()]);
    Route::post('/session', [SessionController::class, 'signIn']);
    Route::get('/session', [SessionController::class, 'show']);
    Route::patch('/session', [SessionController::class, 'selectTeam']);
    Route::delete('/session', [SessionController::class, 'signOut']);
    Route::post('/invitations/accept', [MembersController::class, 'accept']);

    Route::middleware('team')->group(function () {
        Route::get('/reference-data', [TasksController::class, 'reference']);
        Route::get('/me/schedule', [ScheduleController::class, 'index']);
        Route::post('/me/schedule/preview', [ScheduleController::class, 'preview']);
        Route::put('/me/schedule', [ScheduleController::class, 'replace']);
        Route::get('/me/date-changes', [ScheduleController::class, 'changes']);
        Route::post('/me/date-changes', [ScheduleController::class, 'save']);
        Route::patch('/me/date-changes/{change}', [ScheduleController::class, 'save']);
        Route::delete('/me/date-changes/{change}', [ScheduleController::class, 'delete']);
        Route::get('/tasks', [TasksController::class, 'index']);
        Route::post('/tasks', [TasksController::class, 'save']);
        Route::get('/tasks/{task}', [TasksController::class, 'show']);
        Route::patch('/tasks/{task}', [TasksController::class, 'save']);
        Route::post('/plan/preview', [TasksController::class, 'preview']);
        Route::get('/capacity', [CapacityController::class, 'personal']);
        Route::get('/team/capacity', [CapacityController::class, 'team']);
        Route::get('/timers/active', [TimeController::class, 'active']);
        Route::post('/timers', [TimeController::class, 'start']);
        Route::post('/timers/{timer}/stop', [TimeController::class, 'stop']);
        Route::get('/time-entries', [TimeController::class, 'index']);
        Route::post('/time-entries', [TimeController::class, 'save']);
        Route::patch('/time-entries/{entry}', [TimeController::class, 'save']);
        Route::delete('/time-entries/{entry}', [TimeController::class, 'delete']);
        Route::post('/ai/estimates', [AiController::class, 'estimate']);
        Route::post('/ai/plans', [AiController::class, 'recommend']);
        Route::post('/ai/proposals/{proposal}/confirm', [AiController::class, 'confirm']);
        Route::get('/members', [MembersController::class, 'index']);
        Route::patch('/members/{member}/roles', [MembersController::class, 'roles']);
        Route::get('/invitations', [MembersController::class, 'invitations']);
        Route::post('/invitations', [MembersController::class, 'invite']);
    });
});
