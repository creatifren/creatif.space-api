<?php

namespace App\Notifications;

use App\Models\ClientLabel;
use App\Models\SocialApprovalLink;
use App\Support\SharePlan;
use Carbon\CarbonImmutable;

/**
 * Shared wording for the v1.32 emails to a Share plan's approver
 * (prototype G91/G92): whose plan, its address, and dates in the plan's
 * timezone.
 */
final class SharePlanMail
{
    /** "Kopi Senja" for a label; "@kopisenja" for one account. */
    public static function planName(SocialApprovalLink $link): string
    {
        if ($link->kind === SocialApprovalLink::KIND_LABEL) {
            $name = ClientLabel::query()->whereKey($link->client_label_id)->value('name');

            return is_string($name) && $name !== '' ? $name : (string) ($link->client_name ?? 'your brand');
        }

        return (string) ($link->title ?? 'your account');
    }

    public static function url(SocialApprovalLink $link): string
    {
        return SharePlan::url($link) ?? $link->url();
    }

    public static function when(SocialApprovalLink $link, CarbonImmutable $at): string
    {
        $tz = $link->scope_timezone ?: (string) config('app.timezone');

        return $at->setTimezone($tz)->format('D j M, H:i');
    }

    public static function editor(SocialApprovalLink $link): string
    {
        $name = trim((string) $link->user->name);

        return $name !== '' ? $name : 'Your social media manager';
    }

    /** First name only, as the prototype writes it ("Rizal added you…"). */
    public static function first(SocialApprovalLink $link): string
    {
        return explode(' ', self::editor($link))[0];
    }
}
