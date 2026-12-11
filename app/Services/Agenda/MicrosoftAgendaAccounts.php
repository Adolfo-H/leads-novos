<?php

namespace App\Services\Agenda;

use App\Models\AgendaMicrosoftConnection;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

final class MicrosoftAgendaAccounts
{
    public function __construct(private readonly MicrosoftGraphCalendar $graph) {}

    public function schemaReady(): bool
    {
        return Schema::hasTable('ec_agenda_microsoft_connections') && Schema::hasTable('ec_agenda_microsoft_operations');
    }

    public function connection(User $actor): ?AgendaMicrosoftConnection
    {
        if (! $this->schemaReady()) {
            return null;
        }

        return AgendaMicrosoftConnection::query()->where('user_id', $actor->id)->first();
    }

    public function connected(User $actor): bool
    {
        $row = $this->connection($actor);
        if ($row === null || $row->token_cipher === null || ! $this->graph->configured()) {
            return false;
        }

        return $this->matches($row, $actor);
    }

    private function matches(AgendaMicrosoftConnection $row, User $actor): bool
    {
        $expected = $this->graph->allowedEmail($actor->email);

        return $expected !== null && $row->configuration_key === $this->graph->configuration()['key'] && strcasecmp($row->email, $expected) === 0;
    }

    private function lockActor(User $actor): void
    {
        $current = User::query()->whereKey($actor->id)->lockForUpdate()->first();
        if ($current === null || ! $current->isCommercialManager() || ! $current->hasVerifiedEmail() || strcasecmp($current->email, $actor->email) !== 0) {
            throw new MicrosoftAgendaException('Seu acesso à agenda precisa ser confirmado novamente.');
        }
    }

    private function assertSchema(): void
    {
        if (! $this->schemaReady()) {
            throw new MicrosoftAgendaException('A migration da agenda Microsoft ainda não foi aplicada.');
        }
    }

    public function connect(User $actor, string $code, string $verifier, string $configurationKey): void
    {
        $this->assertSchema();
        if ($configurationKey !== $this->graph->configuration()['key']) {
            throw new MicrosoftAgendaException('A configuração Microsoft mudou durante a conexão. Comece novamente.');
        }
        $expected = $this->graph->authorizedEmail($actor->email);
        $token = $this->graph->token(['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier]);
        $identity = $this->graph->identity($token['access_token'], $expected);
        DB::transaction(function () use ($actor, $token, $identity, $configurationKey): void {
            $this->lockActor($actor);
            if ($configurationKey !== $this->graph->configuration()['key'] || $identity['email'] !== $this->graph->authorizedEmail($actor->email)) {
                throw new MicrosoftAgendaException('A autorização local mudou. Comece a conexão novamente.');
            }
            $row = $this->connection($actor);
            if ($row !== null && ($row->remote_id !== $identity['id'] || $row->configuration_key !== $configurationKey) && $this->hasUnresolved($actor)) {
                throw new MicrosoftAgendaException('Resolva as operações pendentes da conta anterior antes de trocar a conta Microsoft.');
            }
            if ($row !== null && $this->hasRecentPending($actor)) {
                throw new MicrosoftAgendaException('Há uma operação Microsoft em processamento. Tente reconectar depois.');
            }
            AgendaMicrosoftConnection::query()->updateOrCreate(['user_id' => $actor->id], [
                'remote_id' => $identity['id'], 'email' => $identity['email'],
                'mailbox_email' => $identity['aliases'][0] ?? $identity['email'],
                'configuration_key' => $configurationKey,
                'token_cipher' => Crypt::encryptString(json_encode($token, JSON_THROW_ON_ERROR)), 'expires_at' => $token['expires_at'],
            ]);
        });
    }

    /** @return array{token:string,remote_id:string,email:string,configuration_key:string} */
    public function access(User $actor): array
    {
        $this->assertSchema();

        return DB::transaction(function () use ($actor): array {
            $this->lockActor($actor);
            $row = $this->connection($actor);
            if ($row === null || $row->token_cipher === null || ! $this->matches($row, $actor)) {
                throw new MicrosoftAgendaException('Conecte sua conta Microsoft para utilizar esta área.');
            }
            try {
                $token = json_decode(Crypt::decryptString($row->token_cipher), true, 8, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                throw new MicrosoftAgendaException('Não foi possível ler a conexão protegida. Reconecte a conta Microsoft.');
            }
            if (! is_array($token) || ! is_string($token['access_token'] ?? null) || ! is_string($token['refresh_token'] ?? null)) {
                throw new MicrosoftAgendaException('Conexão inválida. Reconecte a conta Microsoft.');
            }
            if ($row->expires_at <= time() + 120) {
                $token = $this->graph->token(['grant_type' => 'refresh_token', 'refresh_token' => $token['refresh_token']], $token['refresh_token']);
                $identity = $this->graph->identity($token['access_token'], $row->email);
                if ($identity['id'] !== $row->remote_id) {
                    throw new MicrosoftAgendaException('A conta renovada não corresponde à conta vinculada.');
                }
                $row->update(['token_cipher' => Crypt::encryptString(json_encode($token, JSON_THROW_ON_ERROR)), 'expires_at' => $token['expires_at'], 'mailbox_email' => $identity['aliases'][0] ?? $identity['email']]);
            }

            return ['token' => $token['access_token'], 'remote_id' => $row->remote_id, 'email' => $row->mailbox_email, 'configuration_key' => $row->configuration_key];
        });
    }

    public function disconnect(User $actor): void
    {
        $this->assertSchema();
        DB::transaction(function () use ($actor): void {
            $this->lockActor($actor);
            if ($this->hasRecentPending($actor)) {
                throw new MicrosoftAgendaException('Aguarde a operação em andamento antes de desconectar.');
            }
            // Keep the non-secret identity and unresolved journal across reconnects.
            AgendaMicrosoftConnection::query()->where('user_id', $actor->id)->update(['token_cipher' => null, 'expires_at' => 0]);
        });
    }

    public function hasUnresolved(User $actor): bool
    {
        return $this->schemaReady() && DB::table('ec_agenda_microsoft_operations')->where('user_id', $actor->id)->whereIn('state', ['pending', 'uncertain'])->exists();
    }

    private function hasRecentPending(User $actor): bool
    {
        return DB::table('ec_agenda_microsoft_operations')->where('user_id', $actor->id)->where('state', 'pending')->where('updated_at', '>', now('UTC')->subMinutes(3))->exists();
    }

    /** @return list<array{id:string,kind:string,state:string,created:string,reconcilable:bool}> */
    public function unresolved(User $actor): array
    {
        if (! $this->schemaReady()) {
            return [];
        }
        $rows = DB::table('ec_agenda_microsoft_operations')->where('user_id', $actor->id)->whereIn('state', ['pending', 'uncertain'])->orderBy('created_at')->limit(20)->get(['id', 'kind', 'state', 'created_at', 'updated_at']);
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['id' => (string) $row->id, 'kind' => (string) $row->kind, 'state' => (string) $row->state, 'created' => (string) $row->created_at, 'reconcilable' => $row->state === 'uncertain' || CarbonImmutable::parse((string) $row->updated_at, 'UTC')->lte(now('UTC')->subMinutes(3))];
        }

        return $out;
    }

    /** @param array{token:string,remote_id:string,email:string,configuration_key:string} $access */
    public function reserve(User $actor, array $access, string $operation, string $kind, ?string $eventId): void
    {
        DB::transaction(function () use ($actor, $access, $operation, $kind, $eventId): void {
            $this->lockActor($actor);
            $row = $this->connection($actor);
            if ($row === null || $row->token_cipher === null || ! $this->matches($row, $actor) || $row->remote_id !== $access['remote_id'] || $row->configuration_key !== $access['configuration_key']) {
                throw new MicrosoftAgendaException('A conexão mudou. Atualize a página antes de continuar.');
            }
            if ($this->hasUnresolved($actor)) {
                throw new MicrosoftAgendaException('Existe uma operação sem confirmação. Confira o calendário antes de liberar novas alterações.');
            }
            if (DB::table('ec_agenda_microsoft_operations')->where('id', $operation)->exists()) {
                throw new MicrosoftAgendaException('Esta solicitação já foi processada. Atualize a agenda; não a envie novamente.');
            }
            DB::table('ec_agenda_microsoft_operations')->insert(['id' => $operation, 'user_id' => $actor->id, 'remote_id' => $access['remote_id'], 'kind' => $kind, 'state' => 'pending', 'event_hash' => $eventId === null ? null : hash('sha256', $eventId), 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
        });
    }

    public function finish(User $actor, string $operation, bool $success, ?string $eventId = null): void
    {
        $changes = ['state' => $success ? 'succeeded' : 'uncertain', 'updated_at' => now('UTC')];
        if ($eventId !== null) {
            $changes['event_hash'] = hash('sha256', $eventId);
        }
        if (DB::table('ec_agenda_microsoft_operations')->where('id', $operation)->where('user_id', $actor->id)->where('state', 'pending')->update($changes) !== 1) {
            throw new MicrosoftAgendaException('Não foi possível confirmar o registro local da operação. Confira o calendário Microsoft.');
        }
    }

    public function reconcile(User $actor, string $operation): void
    {
        DB::transaction(function () use ($actor, $operation): void {
            $this->lockActor($actor);
            $row = $this->connection($actor);
            if ($row === null || $row->token_cipher === null || ! $this->matches($row, $actor)) {
                throw new MicrosoftAgendaException('Reconecte a mesma conta para conferir o resultado.');
            }
            $changed = DB::table('ec_agenda_microsoft_operations')->where('id', $operation)->where('user_id', $actor->id)->where('remote_id', $row->remote_id)->where(function ($query): void {
                $query->where('state', 'uncertain')->orWhere(function ($pending): void {
                    $pending->where('state', 'pending')->where('updated_at', '<=', now('UTC')->subMinutes(3));
                });
            })->update(['state' => 'reconciled', 'updated_at' => now('UTC')]);
            if ($changed !== 1) {
                throw new MicrosoftAgendaException('Operação não localizada ou ainda em processamento.');
            }
        });
    }
}
