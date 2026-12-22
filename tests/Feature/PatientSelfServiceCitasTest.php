<?php

namespace Tests\Feature;

use Firebase\JWT\JWT;
use Illuminate\Support\Str;
use Tests\TestCase;

class PatientSelfServiceCitasTest extends TestCase
{
    private string $devSecret = 'ms3-agenda-stock-local-jwt-secret-key-2026';

    private function token(array $roles, ?string $pacienteId): string
    {
        $payload = [
            'iss' => 'http://localhost:8180/realms/dental-platform',
            'aud' => 'ms3-agenda-stock',
            'sub' => 'usr-'.Str::random(6),
            'realm_access' => ['roles' => $roles],
            'exp' => time() + 3600,
        ];
        if ($pacienteId !== null) {
            $payload['paciente_id'] = $pacienteId;
        }

        return JWT::encode($payload, $this->devSecret, 'HS256');
    }

    private function body(string $hora, string $pacienteEnCuerpo): array
    {
        return [
            'odontologo_id' => 'odo-self-'.$hora,
            'consultorio_id' => 'con-self',
            'paciente_id' => $pacienteEnCuerpo,
            'fecha_hora' => '2027-03-01 '.$hora.':00:00',
        ];
    }

    public function test_paciente_agenda_solo_a_su_nombre_ignorando_el_cuerpo(): void
    {
        $res = $this->withToken($this->token(['PACIENTE'], 'pac-propio'))
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/agendamiento/citas', $this->body('10', 'pac-ajeno'));

        $res->assertStatus(201)->assertJsonPath('data.paciente_id', 'pac-propio');
    }

    public function test_paciente_sin_claim_no_puede_agendar(): void
    {
        $this->withToken($this->token(['PACIENTE'], null))
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/agendamiento/citas', $this->body('11', 'pac-x'))
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN_CLAIM');
    }

    public function test_paciente_cancela_su_cita_pero_no_la_de_otro(): void
    {
        $propia = $this->withToken($this->token(['PACIENTE'], 'pac-a'))
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/agendamiento/citas', $this->body('12', 'pac-a'))
            ->assertStatus(201)->json('data.id');

        $this->withToken($this->token(['PACIENTE'], 'pac-b'))
            ->patchJson("/api/agendamiento/citas/{$propia}/cancelar")
            ->assertStatus(404);

        $this->withToken($this->token(['PACIENTE'], 'pac-a'))
            ->patchJson("/api/agendamiento/citas/{$propia}/cancelar")
            ->assertStatus(200)
            ->assertJsonPath('data.estado', 'CANCELADA');
    }

    public function test_paciente_sigue_sin_acceso_al_listado_general(): void
    {
        $this->withToken($this->token(['PACIENTE'], 'pac-a'))
            ->getJson('/api/agendamiento/citas')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN_ROLE');
    }
}
