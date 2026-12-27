<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\EducationalCentre;
use App\Entity\EmailNotificationLog;
use App\Entity\Teacher;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;

use function Symfony\Component\Clock\now;

/**
 * Generic outbound-email notifier for future event-driven notifications (activity reminders,
 * etc.): gates sending on the teacher's own "email notifications enabled" setting, then logs the
 * attempt to EmailNotificationLog when the centre has logging enabled — mirroring the gated-send-
 * then-log pattern, but content-agnostic (callers supply the copy) rather than one method per
 * domain event.
 */
final class NotificationMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly AppSettingsInterface $settings,
        private readonly LoggerInterface $logger,
        private readonly EntityManagerInterface $em,
        #[Autowire(env: 'MAILER_FROM')]
        private readonly string $fromAddress,
        #[Autowire('%app.name%')]
        private readonly string $appName,
    ) {}

    /**
     * @param string $eventKey identifies the triggering event for the log/admin view (e.g. 'activity_reminder'), max 50 chars
     *
     * @return bool whether the email went out — false when the recipient is deactivated, has emails off or no
     *              address, or the transport failed (callers that must tell the sender, like a
     *              manual reminder, report it; the daily digest ignores it)
     */
    public function send(
        Teacher $recipient,
        EducationalCentre $centre,
        string $eventKey,
        string $subject,
        string $heading,
        string $bodyHtml,
        ?string $actionUrl = null,
        ?string $actionLabel = null,
    ): bool {
        // A deactivated account gets nothing: that person can no longer come in to see what it is about.
        if (!$recipient->isActive() || !$this->settings->getForTeacherInCentre('notifications.email_notifications_enabled', $recipient, $centre) || (string) $recipient->getEmail() === '') {
            return false;
        }

        $fullName = $recipient->getName()->getFirstName() . ' ' . $recipient->getName()->getLastName();

        // A space is inserted automatically between the prefix and the original subject — but only
        // when a prefix is actually set, so an unconfigured (empty, the default) prefix never adds
        // a stray leading space of its own.
        $rawPrefix   = $this->settings->getForCentre('notifications.email_subject_prefix', $centre);
        $prefix      = is_string($rawPrefix) ? $rawPrefix : '';
        $fullSubject = $prefix === '' ? $subject : $prefix . ' ' . $subject;

        $email = (new TemplatedEmail())
            ->from(new Address($this->fromAddress, $this->appName))
            ->to(new Address((string) $recipient->getEmail(), $fullName))
            ->subject($fullSubject)
            ->htmlTemplate('email/notification.html.twig')
            ->context([
                'heading'     => $heading,
                'bodyHtml'    => $bodyHtml,
                'actionUrl'   => $actionUrl,
                'actionLabel' => $actionLabel,
            ]);

        $success      = true;
        $errorMessage = null;

        try {
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $e) {
            $success      = false;
            $errorMessage = $e->getMessage();
            $this->logger->error('Could not send the notice "{subject}": {error}', [
                'subject' => $fullSubject,
                'error'   => $errorMessage,
            ]);
        }

        $this->logNotification($centre, $recipient, $fullName, $eventKey, $fullSubject, $success, $errorMessage);

        return $success;
    }

    private function logNotification(
        EducationalCentre $centre,
        Teacher $recipient,
        string $recipientName,
        string $eventKey,
        string $subject,
        bool $success,
        ?string $errorMessage,
    ): void {
        if (!$this->settings->getForCentre('notifications.email_log_enabled', $centre)) {
            return;
        }

        $this->em->persist(new EmailNotificationLog(
            $centre,
            $recipient,
            $recipientName,
            $eventKey,
            $subject,
            $success,
            $errorMessage,
            now(),
        ));
        $this->em->flush();
    }
}
