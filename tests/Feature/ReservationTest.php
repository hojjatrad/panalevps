<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\ServiceStatus;
use App\Exceptions\ShopException;
use App\Models\Reservation;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Orders\ReservationService;
use Tests\TestCase;

final class ReservationTest extends TestCase
{
    private function reservations(): ReservationService
    {
        return app(ReservationService::class);
    }

    /** یک سرویس فعال که تمام شدنش را در تست جلو می‌بریم. */
    private function firstService(User $user): Service
    {
        $orders = app(OrderService::class);

        return $orders->pay($orders->buy($user, $this->product()))->refresh()->service;
    }

    private function endService(Service $service): void
    {
        $service->update(['expires_at' => now()->subMinute()]);
    }

    private function book(User $user, Service $after): Reservation
    {
        $orders = app(OrderService::class);
        $order = $orders->pay($this->reservations()->book($user, $this->product(), $after))->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status, 'رزرو باید همان لحظه پرداخت و ثبت شود');

        return Reservation::query()->where('order_id', $order->id)->sole();
    }

    public function test_booking_is_charged_now_and_builds_nothing_yet(): void
    {
        $user = $this->user(null, ['balance' => 500000]);
        $first = $this->firstService($user);
        $reservation = $this->book($user, $first);

        $this->assertSame(Reservation::WAITING, $reservation->status);
        $this->assertSame(300000, $user->fresh()->balance, 'هر دو سرویس باید همان لحظه پرداخت شوند');
        $this->assertSame(1, Service::query()->count(), 'تا پایان سرویس قبلی سرویس تازه‌ای ساخته نمی‌شود');
        $this->assertSame(0, $this->reservations()->run());
    }

    public function test_reserved_service_starts_when_the_previous_one_expires(): void
    {
        $user = $this->user(null, ['balance' => 500000]);
        $first = $this->firstService($user);
        $reservation = $this->book($user, $first);

        $this->endService($first);
        $this->assertSame(1, $this->reservations()->run());

        $reservation->refresh();
        $next = Service::query()->whereKey($reservation->service_id)->firstOrFail();
        $this->assertSame([Reservation::ACTIVE, ServiceStatus::Active], [$reservation->status, $next->status]);
        $this->assertSame($user->id, $next->user_id, 'سرویس رزروی فقط برای همان مشتری ساخته می‌شود');
        $this->assertSame(2, Service::query()->count());
        $this->assertSame(0, $this->reservations()->run(), 'یک رزرو فقط یک بار فعال می‌شود');
    }

    public function test_cancelling_before_activation_refunds_the_full_amount(): void
    {
        $user = $this->user(null, ['balance' => 500000]);
        $first = $this->firstService($user);
        $reservation = $this->book($user, $first);

        $this->reservations()->cancel($reservation);

        $reservation->refresh();
        $this->assertSame(Reservation::CANCELLED, $reservation->status);
        $this->assertSame(400000, $user->fresh()->balance, 'مبلغ کامل رزرو باید برگردد');
        $this->endService($first);
        $this->assertSame(0, $this->reservations()->run(), 'رزرو لغوشده هرگز فعال نمی‌شود');
    }

    public function test_cancelling_after_activation_is_refused(): void
    {
        $user = $this->user(null, ['balance' => 500000]);
        $first = $this->firstService($user);
        $reservation = $this->book($user, $first);
        $this->endService($first);
        $this->reservations()->run();

        $this->expectException(ShopException::class);
        $this->reservations()->cancel($reservation->refresh());
    }

    public function test_only_the_owner_can_book_a_service(): void
    {
        $owner = $this->user(null, ['balance' => 500000]);
        $theirs = $this->firstService($owner);
        $stranger = $this->user(null, ['balance' => 500000]);

        $this->expectException(ShopException::class);
        $this->reservations()->book($stranger, $this->product(), $theirs);
    }

    public function test_waiting_for_capacity_reminds_at_most_twice(): void
    {
        $user = $this->user(null, ['balance' => 500000]);
        $first = $this->firstService($user);
        $reservation = $this->book($user, $first);
        $this->endService($first);
        Server::query()->update(['is_active' => false]);

        $this->assertSame(0, $this->reservations()->run());
        $reservation->refresh();
        $this->assertSame([1, 1], [$reservation->attempts, $reservation->reminders]);

        $this->assertSame(0, $this->reservations()->run(), 'تلاش دوباره باید انجام شود ولی یادآوری زود نیست');
        $this->assertSame(1, $reservation->refresh()->reminders);

        $this->travel(13)->hours();
        $this->reservations()->run();
        $this->travel(13)->hours();
        $this->reservations()->run();
        $reservation->refresh();
        $this->assertSame(2, $reservation->reminders, 'بیشتر از دو یادآوری نباید برود');
        $this->assertSame(4, $reservation->attempts);

        Server::query()->update(['is_active' => true]);
        $this->assertSame(1, $this->reservations()->run());
        $this->assertSame(Reservation::ACTIVE, $reservation->refresh()->status);
    }

    public function test_admin_reservation_is_free_and_activates_the_same_way(): void
    {
        $user = $this->user(null, ['balance' => 500000]);
        $first = $this->firstService($user);
        $reservation = $this->reservations()->reserveForAdmin($first, $this->product());

        $this->assertSame(0, $reservation->order->total);
        $this->assertSame(400000, $user->fresh()->balance, 'رزرو دستی ادمین از کیف پول کم نمی‌شود');

        $this->endService($first);
        $this->assertSame(1, $this->reservations()->run());
        $this->assertSame(Reservation::ACTIVE, $reservation->refresh()->status);
    }
}
