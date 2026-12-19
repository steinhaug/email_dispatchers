<?php
namespace Steinhaug\EmailRoutesHq;

final class MailResult
{
    public readonly bool $ok;
    public readonly ?string $ref;

    public function __construct(
        public readonly string $status,
        public readonly ?string $code,
        public readonly ?int $log_id = null,
        public readonly ?string $transport = null,
        public readonly ?string $provider_message_id = null,
        public readonly ?string $detail = null,
    ) {
        $this->ok = in_array($status, ['accepted', 'stored'], true);
        $this->ref = $log_id === null ? null : 'MAIL-' . $log_id;
    }
}
