<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\Messenger\Transport;

use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DriverException;
use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\SetupableTransportInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Garde le consommateur de l'outbox `domain_events` en vie quand PostgreSQL est injoignable.
 *
 * `Worker::run()` appelle `$receiver->get()` **sans le protéger** : une base arrêtée faisait donc
 * mourir `messenger:consume domain_events` à chaque essai. Supervisor le relançait, mais une commande
 * qui meurt avant `startsecs` compte comme un démarrage raté : au bout de `startretries`, soit environ
 * quatre minutes de panne, il la passait `FATAL`. La base revenue, plus rien ne publiait : chaque fait
 * restait dans l'outbox jusqu'à un `supervisorctl start` à la main. Une panne temporaire de la base
 * devenait un arrêt définitif de la publication.
 *
 * Ce décorateur reconnaît l'indisponibilité, journalise, **attend** — 1 s, doublé à chaque échec,
 * plafonné à 30 s — puis rend « aucun message ». Le worker reste en vie et reprend l'outbox dès le
 * retour de la base, quel que soit le gestionnaire de processus : Supervisor aujourd'hui, Kubernetes
 * demain, où la même panne aurait produit un `CrashLoopBackOff`.
 *
 * ## Ce qui compte comme « injoignable »
 *
 * `DoctrineReceiver` enveloppe toute erreur DBAL dans une `TransportException` ; la cause est
 * examinée ici :
 *
 * - une `ConnectionException` de DBAL : serveur introuvable ou refusant la connexion (SQLSTATE
 *   `08006`), et sa sous-classe `ConnectionLost`, connexion coupée par l'arrêt du serveur
 *   (« terminating connection due to administrator command ») ;
 * - les SQLSTATE `57P01` à `57P03` qui ne seraient pas convertis en `ConnectionException` : arrêt,
 *   crash ou démarrage en cours du serveur.
 *
 * **Tout le reste remonte tel quel** : une table absente, une erreur de syntaxe, une donnée illisible
 * ne se résoudront pas en attendant, et le processus doit mourir bruyamment.
 *
 * Une limite connue : PDO rapporte **tout** échec de connexion en `08006`, mot de passe refusé
 * compris. Une configuration fausse fait donc attendre ce consommateur au lieu de le tuer. Elle ne
 * passe pas inaperçue pour autant : chaque essai journalise un avertissement, et l'API, qui partage la
 * configuration, répond en erreur.
 *
 * ## Le retour de la base n'a pas besoin d'autre preuve
 *
 * Contrairement à SQS, la réception Doctrine est synchrone : un `get()` qui rend la main sans lever a
 * réellement interrogé la base. Rien n'est non plus à jeter après l'échec : DBAL ferme d'elle-même
 * une connexion perdue, et rouvre la suivante à la première requête.
 *
 * ## Il reprend toutes les capacités du transport
 *
 * `DoctrineTransport` est aussi `Setupable`, `MessageCountAware`, `Listable` et `Keepalive`.
 * Messenger active chacune de ces fonctions par `instanceof` sur le transport : un décorateur qui en
 * oublierait une la ferait disparaître **sans erreur** (`messenger:stats` cesserait de lister la
 * file). Chacune délègue donc au transport décoré. `send()` aussi : c'est le chemin nominal de
 * l'outbox, l'INSERT dans la transaction de l'agrégat, et il n'est pas touché.
 */
#[AsDecorator(decorates: 'messenger.transport.domain_events')]
final class DatabaseOutageTolerantTransport implements TransportInterface, SetupableTransportInterface, MessageCountAwareInterface, ListableReceiverInterface, KeepaliveReceiverInterface
{
    private const int MAX_WAIT_SECONDS = 30;

    /** Arrêt administrateur, arrêt après crash, serveur qui démarre ou s'arrête. */
    private const array SERVER_UNAVAILABLE_SQL_STATES = ['57P01', '57P02', '57P03'];

    private int $failedAttempts = 0;

    public function __construct(
        #[AutowireDecorated]
        private readonly TransportInterface $inner,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function get(): iterable
    {
        try {
            $envelopes = iterator_to_array($this->inner->get(), false);
        } catch (TransportException $exception) {
            if (!$this->isUnavailability($exception)) {
                throw $exception;
            }

            $this->waitBeforeNextAttempt($exception);

            return [];
        }

        $this->noteTheDatabaseIsBack();

        return $envelopes;
    }

    public function ack(Envelope $envelope): void
    {
        $this->inner->ack($envelope);
    }

    public function reject(Envelope $envelope): void
    {
        $this->inner->reject($envelope);
    }

    public function send(Envelope $envelope): Envelope
    {
        return $this->inner->send($envelope);
    }

    public function setup(): void
    {
        if ($this->inner instanceof SetupableTransportInterface) {
            $this->inner->setup();
        }
    }

    public function getMessageCount(): int
    {
        if (!$this->inner instanceof MessageCountAwareInterface) {
            throw new LogicException(sprintf('The decorated transport %s cannot count its messages.', $this->inner::class));
        }

        return $this->inner->getMessageCount();
    }

    public function all(?int $limit = null): iterable
    {
        return $this->listable()->all($limit);
    }

    public function find(mixed $id): ?Envelope
    {
        return $this->listable()->find($id);
    }

    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        if ($this->inner instanceof KeepaliveReceiverInterface) {
            $this->inner->keepalive($envelope, $seconds);
        }
    }

    private function listable(): ListableReceiverInterface
    {
        if (!$this->inner instanceof ListableReceiverInterface) {
            throw new LogicException(sprintf('The decorated transport %s cannot list its messages.', $this->inner::class));
        }

        return $this->inner;
    }

    private function noteTheDatabaseIsBack(): void
    {
        if (0 === $this->failedAttempts) {
            return;
        }

        $this->logger->info('Outbox database reachable again after {attempts} failed attempts.', [
            'attempts' => $this->failedAttempts,
        ]);
        $this->failedAttempts = 0;
    }

    private function waitBeforeNextAttempt(TransportException $exception): void
    {
        ++$this->failedAttempts;
        $seconds = min(2 ** ($this->failedAttempts - 1), self::MAX_WAIT_SECONDS);

        $this->logger->warning('Outbox database unreachable, the consumer waits {seconds} s before attempt {attempt}.', [
            'seconds' => $seconds,
            'attempt' => $this->failedAttempts + 1,
            'exception' => $exception,
        ]);

        $this->clock->sleep($seconds);
    }

    private function isUnavailability(TransportException $exception): bool
    {
        $cause = $exception->getPrevious();

        if ($cause instanceof ConnectionException) {
            return true;
        }

        return $cause instanceof DriverException
            && in_array($cause->getSQLState(), self::SERVER_UNAVAILABLE_SQL_STATES, true);
    }
}
