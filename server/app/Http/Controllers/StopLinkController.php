<?php

namespace App\Http\Controllers;

use App\Domain\Messages\Messaging;
use App\Models\Church;
use App\Models\MessageRecipient;
use Illuminate\Http\Response;

/**
 * The link at the foot of every e-mail to members: a page that asks, then stops e-mails to that address. Asking
 * first means a mail program that opens links to check them does not stop the e-mails by itself. The link is signed,
 * so it cannot be made up for someone else's address.
 */
final class StopLinkController
{
    public function show(string $recipient): Response
    {
        [$r, $church] = $this->find($recipient);

        return $this->page($church, $r->address
            ? '<p>Stop e-mails from '.e($church).' to <strong>'.e($r->address).'</strong>?</p><form method="post"><button type="submit">Stop the e-mails</button></form>'
            : '<p>This link no longer works.</p>');
    }

    public function stop(string $recipient, Messaging $messaging): Response
    {
        [$r, $church] = $this->find($recipient);
        $messaging->stopByLink($r);

        return $this->page($church, '<p>Done. '.e($church).' will send no more e-mails to this address. To hear from the church again, tell them in person.</p>');
    }

    /** @return array{0: MessageRecipient, 1: string} */
    private function find(string $id): array
    {
        $r = MessageRecipient::query()->whereKey($id)->whereHas('message', fn ($q) => $q->where('channel', 'email'))->firstOrFail();

        return [$r, (string) Church::query()->whereKey($r->church_id)->value('name')];
    }

    private function page(string $church, string $body): Response
    {
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<meta name="robots" content="noindex"><title>E-mails from '.e($church).'</title><style>body{font-family:system-ui,sans-serif;max-width:32rem;'
            .'margin:4rem auto;padding:0 1rem;line-height:1.5;color:#222}button{font:inherit;padding:.5rem 1rem;border-radius:6px;border:1px solid #444;'
            .'background:#222;color:#fff;cursor:pointer}@media(prefers-color-scheme:dark){body{background:#111;color:#eee}button{background:#eee;color:#111}}</style>'
            .'</head><body><h1>'.e($church).'</h1>'.$body.'</body></html>';

        return response($html)->header('Cache-Control', 'no-store');
    }
}
