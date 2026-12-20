<?php

namespace Tests\Feature;

use App\Models\Beverage;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Nevela\Laravel\Access\Access;
use Tests\TestCase;

/**
 * Push notifications, which are Nevela's own since 0.38: a phone is registered with the
 * sign-in it was made by, and every bell notice goes out as one push. So each thing that
 * happens to an order reaches each phone once: the administrators when a customer orders or
 * cancels, the customer when the shop moves their order along.
 */
class PushNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private const EXPO = 'https://exp.host/--/api/v2/push/send';

    private const ADMIN_PHONE = 'ExponentPushToken[admin-phone]';

    private const KATO_PHONE = 'ExponentPushToken[kato-phone]';

    private User $admin;

    private User $kato;

    private Beverage $mango;

    /** What Expo answers, and with which status. */
    private array $expo = [['data' => [['status' => 'ok', 'id' => 'x']]], 200];

    /** @var array<string, string> each person's sign-in, as the phone app holds it */
    private array $bearer = [];

    protected function setUp(): void
    {
        parent::setUp();
        // Nevela pushes after the answer is sent; here, straight away, so it can be counted.
        $this->withoutDefer();
        Http::fake([self::EXPO => fn () => Http::response(...$this->expo)]);
        $this->admin = User::factory()->create(['email' => 'owner@example.com']);
        Access::grant($this->admin, 'ADMIN');
        $this->kato = User::factory()->create(['email' => 'kato@example.com', 'name' => 'Kato']);
        Access::grant($this->kato, 'CUSTOMER');
        $juices = Category::query()->create(['name' => 'Juices']);
        $this->mango = Beverage::query()->create(['name' => 'Mango Juice', 'price' => 4000, 'size' => 'medium', 'category_id' => $juices->id, 'available' => true]);

        $this->bearer['admin'] = $this->signIn('owner@example.com');
        $this->bearer['kato'] = $this->signIn('kato@example.com');
        $this->as('admin')->putJson('/api/_nevela/push-tokens', ['token' => self::ADMIN_PHONE, 'platform' => 'android'])->assertOk();
        $this->as('kato')->putJson('/api/_nevela/push-tokens', ['token' => self::KATO_PHONE, 'platform' => 'android'])->assertOk();
    }

    /** Signed in as the phone app signs in: a sign-in of Nevela's own, which a phone is tied to. */
    private function signIn(string $email): string
    {
        return (string) $this->postJson('/api/auth/token', ['email' => $email, 'password' => 'password', 'deviceName' => 'Phone'])
            ->assertSuccessful()->json('token');
    }

    private function as(string $who): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->bearer[$who]);
    }

    /** @return list<array<string, mixed>> every message sent to Expo */
    private function pushed(): array
    {
        return Http::recorded()->flatMap(fn (array $pair) => $pair[0]->data())->values()->all();
    }

    private function placeOrder(): string
    {
        $this->as('kato')->postJson('/api/orders', [
            'customer' => 'Kato', 'email' => 'kato@example.com', 'phone' => '0700000000', 'delivery' => 'collection',
            'items' => [['beverageId' => $this->mango->id, 'quantity' => 2]],
        ])->assertCreated();

        return (string) DB::table('orders')->value('id');
    }

    public function test_only_a_real_expo_token_is_registered_and_a_phone_follows_who_signed_in_last(): void
    {
        $this->as('kato')->putJson('/api/_nevela/push-tokens', ['token' => 'not-a-token'])->assertUnprocessable();
        // The admin's phone, now signed in as Kato: it is Kato's.
        $this->as('kato')->putJson('/api/_nevela/push-tokens', ['token' => self::ADMIN_PHONE])->assertOk();
        $this->assertSame((string) $this->kato->id, (string) DB::table('nevela_push_tokens')->where('token', self::ADMIN_PHONE)->value('user_id'));
        $this->assertSame(2, DB::table('nevela_push_tokens')->count());
    }

    public function test_the_admin_gets_one_push_when_a_customer_orders_and_not_the_customer(): void
    {
        $id = $this->placeOrder();

        $messages = $this->pushed();
        $this->assertCount(1, $messages);
        $this->assertSame(self::ADMIN_PHONE, $messages[0]['to']);
        $this->assertMatchesRegularExpression('/JM-\d+/', $messages[0]['title']);
        $this->assertSame("/dashboard/orders/{$id}", $messages[0]['data']['url']);
    }

    public function test_the_customer_gets_one_push_when_the_shop_moves_their_order_along(): void
    {
        $id = $this->placeOrder();
        $before = count($this->pushed());

        $this->as('admin')->postJson("/api/orders/{$id}/_actions/accept", ['input' => []])->assertSuccessful();

        $messages = array_slice($this->pushed(), $before);
        $this->assertCount(1, $messages);
        $this->assertSame(self::KATO_PHONE, $messages[0]['to']);
        $this->assertMatchesRegularExpression('/^Your order JM-\d+ is now Accepted$/', $messages[0]['title']);
    }

    public function test_the_admin_gets_one_push_when_a_customer_cancels(): void
    {
        $id = $this->placeOrder();
        $before = count($this->pushed());

        $this->as('kato')->postJson("/api/orders/{$id}/_actions/cancel", ['input' => []])->assertSuccessful();

        $messages = array_slice($this->pushed(), $before);
        $this->assertCount(1, $messages);
        $this->assertSame(self::ADMIN_PHONE, $messages[0]['to']);
        $this->assertMatchesRegularExpression('/^Order JM-\d+ is now Cancelled$/', $messages[0]['title']);
    }

    public function test_signing_out_stops_the_pushes_and_a_phone_expo_says_is_gone_is_forgotten(): void
    {
        $this->as('kato')->deleteJson('/api/_nevela/push-tokens/'.rawurlencode(self::KATO_PHONE))->assertOk();
        $this->assertFalse(DB::table('nevela_push_tokens')->where('token', self::KATO_PHONE)->exists());

        $this->expo = [['data' => [['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']]]], 200];
        $this->placeOrder();
        $this->assertFalse(DB::table('nevela_push_tokens')->where('token', self::ADMIN_PHONE)->exists());
    }

    public function test_expo_being_down_never_fails_the_order(): void
    {
        $this->expo = ['down', 503];
        $this->placeOrder();
        $this->assertSame(1, DB::table('orders')->count());
    }
}
