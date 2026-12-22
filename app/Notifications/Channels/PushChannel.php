<?php

namespace App\Notifications\Channels;

use App\Models\DeviceToken;
use App\Models\User;
use App\Support\Apns;
use App\Support\Fcm;
use Illuminate\Notifications\Notification;

/**
 * Push to every phone the person registered (Android: FCM, iPhone: APNs). A notification takes
 * part by implementing toPush(): ['title' => …, 'body' => …, 'url' => …];
 * `url` is an app path the tap opens.
 */
class PushChannel
{
    /**
     * [PushChannel::class] when this person can get a push at all: the switch
     * is on and a phone is registered whose service is set up.
     *
     * @return list<class-string>
     */
    public static function when(object $notifiable): array
    {
        if (! $notifiable instanceof User || ! $notifiable->pushEnabled()) {
            return [];
        }

        $platforms = array_keys(array_filter(['android' => Fcm::configured(), 'ios' => Apns::configured()]));
        if ($platforms === []) {
            return [];
        }

        return $notifiable->deviceTokens()->whereIn('platform', $platforms)->exists() ? [self::class] : [];
    }

    public function send(object $notifiable, Notification $notification): void
    {
        if (! $notifiable instanceof User || ! method_exists($notification, 'toPush')) {
            return;
        }
        /** @var array{title: string, body: string, url: string} $push */
        $push = $notification->toPush($notifiable);
        $notifiable->deviceTokens()->get()->each(function (DeviceToken $device) use ($push): void {
            $service = $device->platform === 'ios' ? Apns::class : Fcm::class;
            $result = $service::send($device->token, $push['title'], $push['body'], ['url' => $push['url']]);
            if ($result === Fcm::GONE) {
                $device->delete();
            }
        });
    }
}
