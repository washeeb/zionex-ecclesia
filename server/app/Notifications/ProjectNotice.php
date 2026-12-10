<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** The bell: someone was asked to lead a project or given a task. */
final class ProjectNotice extends Notification
{
    public function __construct(private readonly string $title, private readonly string $body, private readonly string $url) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => 'project', 'title' => $this->title, 'body' => $this->body, 'url' => $this->url];
    }
}
