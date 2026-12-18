<?php

use App\Http\Controllers\ApplyFormController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BotPictureController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FollowUpController;
use App\Http\Controllers\ManyChatChoiceController;
use App\Http\Controllers\ManyChatController;
use App\Http\Controllers\ManyChatIncomingController;
use App\Http\Controllers\ManyChatTypingController;
use App\Http\Controllers\MessengerBotController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderSummaryPictureController;
use App\Http\Controllers\PerformanceController;
use App\Http\Controllers\PredictionController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SalesRepController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SmsController;
use App\Http\Controllers\SmsIncomingController;
use App\Http\Controllers\StockCountController;
use App\Http\Controllers\StoreApplicationController;
use App\Http\Controllers\StoreController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WebOrderController;
use App\Http\Middleware\CompressResponse;
use App\Http\Middleware\EnsureSuperAdmin;
use Illuminate\Support\Facades\Route;

// Public: signing in, and product pictures (image tags cannot send a sign-in token).
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::get('products/{product}/image', [ProductController::class, 'image']);

// Public landing page: what is on offer, and placing an order (cash on delivery).
Route::get('/offers', [WebOrderController::class, 'offers']);
Route::post('/web-orders', [WebOrderController::class, 'store'])->middleware('throttle:5,1');

// Public: ManyChat posts each Messenger message here. The shared secret in the request is the check.
Route::post('/manychat/incoming', ManyChatIncomingController::class)->middleware('throttle:600,1');
Route::post('/manychat/choice', ManyChatChoiceController::class)->middleware('throttle:300,1');
Route::match(['get', 'post'], '/manychat/typing', ManyChatTypingController::class)->middleware('throttle:600,1');

// Public: the phone that sends and receives the texts posts each arriving text here. The long random code is the check.
Route::post('/sms/incoming/{token}', SmsIncomingController::class)->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:300,1,sms-incoming');

// Public: a picture the bot sends. Messenger fetches it from here; the long random code in the address is the check.
Route::get('/bot-pictures/{file}', [BotPictureController::class, 'file'])->where('file', '[A-Za-z0-9]{40}\.(jpg|png)')->middleware('throttle:600,1');

// Public: the order summary picture of one order, for a day. Same check: the long random code in the address.
Route::get('/order-summaries/{file}', OrderSummaryPictureController::class)->where('file', '[A-Za-z0-9]{40}\.jpg')->middleware('throttle:300,1,order-summaries');

// Public: the application form a customer opens from the bot's button in Messenger.
// The long random code in the link is the check. The per-minute limits are roomy because many
// phones on one mobile network share a single internet address. Each limit counts on its own.
// What the form asks for is sent squeezed (gzip): a province's place list is about 25 KB plain, 5 KB squeezed.
Route::get('/apply/places/{province}', [ApplyFormController::class, 'places'])->middleware(['throttle:240,1,apply-places', CompressResponse::class]);
Route::get('/apply/{token}', [ApplyFormController::class, 'show'])->middleware(['throttle:120,1,apply-show', CompressResponse::class]);
Route::post('/apply/{token}', [ApplyFormController::class, 'submit'])->middleware('throttle:30,1,apply-submit');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Representatives and the super admin: view products, view customers, record
    // orders (they drive the stock prediction), and manage follow-ups.
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/stores', [StoreController::class, 'index']);
    Route::get('/stores/export', [StoreController::class, 'export'])->middleware(EnsureSuperAdmin::class);
    Route::get('/stores/{store}', [StoreController::class, 'show']);
    Route::post('/stores/{store}/orders', [OrderController::class, 'store']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::delete('/orders/{order}', [OrderController::class, 'destroy']);
    Route::get('/predictions', [PredictionController::class, 'index']);
    Route::get('/follow-ups', [FollowUpController::class, 'index']);
    Route::post('/follow-ups', [FollowUpController::class, 'store']);
    Route::post('/follow-ups/{followUp}/complete', [FollowUpController::class, 'complete']);
    Route::post('/follow-ups/{followUp}/sent-message', [FollowUpController::class, 'sentMessage'])->middleware('throttle:30,1');
    Route::get('/sales-reps', [SalesRepController::class, 'index']);

    // Super admin only.
    Route::middleware(EnsureSuperAdmin::class)->group(function () {
        Route::get('/dashboard', DashboardController::class);

        Route::post('/stores', [StoreController::class, 'store']);
        Route::put('/stores/{store}', [StoreController::class, 'update']);
        Route::delete('/stores/{store}', [StoreController::class, 'destroy']);
        Route::post('/stores/{store}/sales', [SaleController::class, 'store']);
        Route::delete('/sales/{sale}', [SaleController::class, 'destroy']);
        Route::post('/stores/{store}/stock-counts', [StockCountController::class, 'store']);

        Route::get('/performance', [PerformanceController::class, 'index']);

        Route::get('/settings', [SettingsController::class, 'show']);
        Route::put('/settings', [SettingsController::class, 'update']);

        // Messenger bot instructions (Settings > Messenger Bot).
        Route::get('/messenger-bot', [MessengerBotController::class, 'show']);
        Route::put('/messenger-bot', [MessengerBotController::class, 'update']);
        Route::post('/messenger-bot/versions/{version}/restore', [MessengerBotController::class, 'restore']);
        Route::post('/messenger-bot/test', [MessengerBotController::class, 'test'])->middleware('throttle:20,1');
        // ManyChat connection (Settings > ManyChat connection).
        Route::get('/manychat', [ManyChatController::class, 'show']);
        Route::put('/manychat', [ManyChatController::class, 'update'])->middleware('throttle:20,1');
        Route::post('/manychat/secret', [ManyChatController::class, 'secret'])->middleware('throttle:10,1');
        Route::post('/manychat/check', [ManyChatController::class, 'check'])->middleware('throttle:20,1');
        // The phone for text messages (Settings > Text messages (SMS)).
        Route::get('/sms', [SmsController::class, 'show']);
        Route::put('/sms', [SmsController::class, 'update'])->middleware('throttle:20,1,sms-settings');
        Route::post('/sms/check', [SmsController::class, 'check'])->middleware('throttle:20,1,sms-check');
        Route::post('/sms/connect', [SmsController::class, 'connect'])->middleware('throttle:10,1,sms-connect');
        Route::post('/sms/test', [SmsController::class, 'test'])->middleware('throttle:5,1,sms-test');
        // Free-trial applications (Applications page).
        Route::get('/applications', [StoreApplicationController::class, 'index']);
        Route::post('/applications', [StoreApplicationController::class, 'store'])->middleware('throttle:30,1');
        Route::get('/applications/{application}', [StoreApplicationController::class, 'show']);
        Route::post('/applications/{application}/check', [StoreApplicationController::class, 'check'])->middleware('throttle:10,1');
        Route::post('/applications/{application}/decide', [StoreApplicationController::class, 'decide']);
        Route::delete('/applications/{application}', [StoreApplicationController::class, 'destroy']);
        Route::get('/applications/{application}/files/{file}', [StoreApplicationController::class, 'file']);

        // Messenger conversations (Conversations page) and the test chat.
        Route::get('/conversations', [ConversationController::class, 'index']);
        Route::post('/conversations/test', [ConversationController::class, 'startTest'])->middleware('throttle:20,1');
        Route::get('/conversations/{conversation}', [ConversationController::class, 'show']);
        Route::put('/conversations/{conversation}', [ConversationController::class, 'update']);
        Route::delete('/conversations/{conversation}', [ConversationController::class, 'destroy']);
        Route::post('/conversations/{conversation}/choose', [ConversationController::class, 'choose'])->middleware('throttle:30,1');
        Route::post('/conversations/{conversation}/customer-message', [ConversationController::class, 'customerMessage'])->middleware('throttle:30,1');
        Route::post('/conversations/{conversation}/staff-message', [ConversationController::class, 'staffMessage'])->middleware('throttle:30,1');
        Route::post('/conversations/{conversation}/answer', [ConversationController::class, 'answer'])->middleware('throttle:60,1');
        Route::post('/conversations/{conversation}/notes', [ConversationController::class, 'addNote'])->middleware('throttle:30,1');
        Route::delete('/conversations/{conversation}/notes/{note}', [ConversationController::class, 'deleteNote']);
        Route::get('/conversations/{conversation}/messages/{message}/image', [ConversationController::class, 'image']);

        Route::post('/messenger-bot/photo-check', [MessengerBotController::class, 'photoCheck'])->middleware('throttle:10,1');
        // Pictures the bot can send (Settings > Pictures the bot can send).
        Route::get('/bot-pictures', [BotPictureController::class, 'index']);
        Route::post('/bot-pictures', [BotPictureController::class, 'store'])->middleware('throttle:30,1');
        Route::put('/bot-pictures/{picture}', [BotPictureController::class, 'update']);
        Route::delete('/bot-pictures/{picture}', [BotPictureController::class, 'destroy']);

        Route::apiResource('sales-reps', SalesRepController::class)->except(['index', 'show']);

        Route::post('/products', [ProductController::class, 'store']);
        // Multipart updates (with a picture) come as POST, since PHP does not parse files on PUT.
        Route::post('products/{product}', [ProductController::class, 'update']);
        Route::put('products/{product}', [ProductController::class, 'update']);
        Route::delete('products/{product}', [ProductController::class, 'destroy']);
        Route::delete('products/{product}/image', [ProductController::class, 'destroyImage']);

        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::delete('/users/{user}', [UserController::class, 'destroy']);
        Route::get('/login-logs', [UserController::class, 'loginLogs']);

        Route::get('/web-orders', [WebOrderController::class, 'index']);
        Route::put('/web-orders/{webOrder}', [WebOrderController::class, 'update']);
        Route::delete('/web-orders/{webOrder}', [WebOrderController::class, 'destroy']);
    });
});
