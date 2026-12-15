<?php

namespace App\Support\Push;

/**
 * One alert as a phone shows it. A locked phone shows only the title, so the title names the kind
 * of event and never a machine, a person or an address; the body says which and why once the phone
 * is unlocked. The path is the page it opens, relative to the panel the app is signed in to, and
 * the thread groups alerts about the same thing together.
 */
final readonly class PushMessage
{
    public function __construct(
        public string $title,
        public string $body,
        public string $path,
        public string $thread,
    ) {}

    /** @return array{title: string, body: string, path: string, thread: string} */
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'path' => $this->path,
            'thread' => $this->thread,
        ];
    }
}
