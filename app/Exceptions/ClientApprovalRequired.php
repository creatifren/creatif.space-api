<?php

namespace App\Exceptions;

use App\Models\ClientLabel;
use App\Support\SharePlan;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * A send, in the app or through a connected one, of a post whose client
 * approves first, in a way that cannot wait for them (publish now, a retry, or a
 * yes in their place). 409: nothing went out, who is asked, what to do.
 */
class ClientApprovalRequired extends RuntimeException
{
    public const CODE = 'client_approval_required';

    private function __construct(string $message, public readonly string $nextStep, private readonly ClientLabel $client)
    {
        parent::__construct($message);
    }

    /** Publish now: the client approves a post for a time, so it needs one. */
    public static function needsTime(ClientLabel $client): self
    {
        return new self(
            'Nothing was published: '.self::who($client).' approves this post first, so it cannot go out right now.',
            'Pick a time and schedule it: the post then waits for the client and goes out at that time once they approve.',
            $client,
        );
    }

    public static function retry(ClientLabel $client): self
    {
        return new self(
            'Nothing was sent: '.self::who($client).' approves posts on these channels first, and never approved this one.',
            'Make a new draft for the channels that failed and schedule it: it then waits for the client.',
            $client,
        );
    }

    public static function decidedByOwner(ClientLabel $client): self
    {
        return new self(
            'Nothing was approved: '.self::who($client).' approves this post, not the account that made it.',
            'Wait for the client to approve it on their Share plan link.',
            $client,
        );
    }

    /** An approval link through a connected app goes to the client who approves, nobody else. */
    public static function otherApprover(ClientLabel $client): self
    {
        return new self(
            'No link was made: '.self::who($client).' (client '.$client->name.') approves posts on these channels, so a link to another address cannot approve them.',
            'Use the client\'s own Share plan link, or send this one to '.$client->approver_email.'. For a plan with several clients, name only this client\'s channels.',
            $client,
        );
    }

    private static function who(ClientLabel $client): string
    {
        return $client->approver_name ?: (string) $client->approver_email;
    }

    /** @return array{code: string, message: string, next_step: string, client_approval: array<string, string|null>} */
    public function body(): array
    {
        return [
            'code' => self::CODE,
            'message' => $this->getMessage(),
            'next_step' => $this->nextStep,
            'client_approval' => SharePlan::approvalInfo($this->client),
        ];
    }

    public function render(): JsonResponse
    {
        return response()->json($this->body(), 409);
    }
}
