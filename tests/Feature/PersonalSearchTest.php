<?php

namespace Tests\Feature;

use App\Http\Controllers\PersonalController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PersonalSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction(
            'CONCAT',
            static fn (...$parts) => implode('', $parts)
        );

        Schema::create('personal', function (Blueprint $table): void {
            $table->string('dniPersonal')->primary();
            $table->string('nombre')->nullable();
            $table->string('apellido')->nullable();
            $table->string('correo')->nullable();
            $table->string('estado');
            $table->unsignedInteger('cargoPersonal_idcargoPersonal')->nullable();
        });
        Schema::create('cargopersonal', function (Blueprint $table): void {
            $table->increments('idcargoPersonal');
            $table->string('descripcion')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('personal');
        Schema::dropIfExists('cargopersonal');

        parent::tearDown();
    }

    public function test_search_matches_full_name_and_surname(): void
    {
        DB::table('personal')->insert([
            [
                'dniPersonal' => '12345678',
                'nombre' => 'Angelo',
                'apellido' => 'Bendezu',
                'estado' => '1',
            ],
            [
                'dniPersonal' => '87654321',
                'nombre' => 'Angelo',
                'apellido' => 'Otro',
                'estado' => '1',
            ],
        ]);

        $view = app(PersonalController::class)->index(
            Request::create('/modulos/personal', 'GET', ['q' => 'ANGELO BENDEZU'])
        );

        $names = $view->getData()['items']
            ->getCollection()
            ->pluck('nombre_completo')
            ->all();

        $this->assertSame(['Angelo Bendezu'], $names);
    }
}
