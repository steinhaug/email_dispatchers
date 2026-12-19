<?php
namespace Steinhaug\EmailRoutesHq;

use Postmark\PostmarkClient;

final class PostmarkMailer extends PostmarkClient
{
    public function sendMessage(array $message): mixed
    {
        // sendEmail() defaults a missing ErrorCode to zero. Preserve the SDK's decoded response.
        return $this->processRestRequest('POST', '/email', $message);
    }
}
