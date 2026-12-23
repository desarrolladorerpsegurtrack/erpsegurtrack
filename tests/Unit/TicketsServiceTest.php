<?php

namespace Tests\Unit;

use App\Services\TicketsService;
use App\Services\TicketFuelCsvService;
use App\Support\TicketTempDataReservations;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TicketsServiceTest extends TestCase
{
    public function test_finishing_a_gestion_keeps_unpaid_quotes_executable_and_paid_quotes_finalized(): void
    {
        Schema::create('cotizacion', function (Blueprint $table): void {
            $table->string('nroCotizacion')->primary();
            $table->string('batch_id')->nullable();
            $table->string('estado');
            $table->decimal('total', 20, 2);
        });
        Schema::create('cuentasporcobrar', function (Blueprint $table): void {
            $table->increments('idcuentasPorCobrar');
            $table->string('descripcion');
            $table->string('estado');
        });
        DB::table('cotizacion')->insert([
            ['nroCotizacion' => 'Q-PENDING', 'batch_id' => 'B-1', 'estado' => '2', 'total' => 100],
            ['nroCotizacion' => 'Q-PAID', 'batch_id' => 'B-1', 'estado' => '2', 'total' => 200],
            ['nroCotizacion' => 'Q-LEGACY-FINAL', 'batch_id' => 'B-1', 'estado' => '4', 'total' => 300],
            ['nroCotizacion' => 'Q-VOID', 'batch_id' => 'B-1', 'estado' => '5', 'total' => 400],
        ]);
        DB::table('cuentasporcobrar')->insert([
            ['descripcion' => 'COTIZACION:Q-PENDING', 'estado' => 'NUEVO'],
            ['descripcion' => 'COTIZACION:Q-PAID', 'estado' => 'CANCELADO'],
            ['descripcion' => 'COTIZACION:Q-LEGACY-FINAL', 'estado' => 'NUEVO'],
        ]);
        $publishedStates = [];

        app(TicketsService::class)->finalizeTicketQuoteStatuses(
            'B-1',
            static function (string $resource, string $id, string $event, array $data) use (&$publishedStates): void {
                $publishedStates[$id] = $data['estado'];
            }
        );

        $this->assertSame('3', DB::table('cotizacion')->where('nroCotizacion', 'Q-PENDING')->value('estado'));
        $this->assertSame('4', DB::table('cotizacion')->where('nroCotizacion', 'Q-PAID')->value('estado'));
        $this->assertSame('3', DB::table('cotizacion')->where('nroCotizacion', 'Q-LEGACY-FINAL')->value('estado'));
        $this->assertSame('5', DB::table('cotizacion')->where('nroCotizacion', 'Q-VOID')->value('estado'));
        $this->assertSame([
            'Q-PENDING' => '3',
            'Q-PAID' => '4',
            'Q-LEGACY-FINAL' => '3',
        ], $publishedStates);
    }

    public function test_vista_seven_displays_finalization_errors(): void
    {
        session()->flash('error', 'No se pudo finalizar el ticket.');

        $html = view('vistas.vista_7', [
            'title' => 'Resumen Final del Ticket',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 7],
            'currentStep' => 7,
            'totalSteps' => 7,
            'cotizaciones' => [],
            'readerMode' => false,
        ])->render();

        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('No se pudo finalizar el ticket.', $html);
    }

    public function test_vista_seven_displays_fuel_csv_download_for_combustible_units(): void
    {
        $html = view('vistas.vista_7', [
            'title' => 'Resumen Final del Ticket',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 7],
            'currentStep' => 7,
            'totalSteps' => 7,
            'readerMode' => false,
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'cotizacionesComentarios' => collect([]),
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'cantidad' => 1,
                    'producto' => 'Equipo',
                    'imeis_seleccionados' => ['IMEI-10'],
                    'placas_seleccionadas' => ['ABC-123'],
                    'numeros_seleccionados' => ['999111222'],
                    'planes_seleccionados' => [[]],
                ]
            ],
            'servicios' => [],
            'credentialServices' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'fuelCsvByEquipmentUnit' => [
                '10:0' => [
                    [
                        'key' => '25_0',
                        'label' => 'Sensor combustible',
                        'fileName' => 'tabla-combustible.csv',
                        'downloadUrl' => '/modulos/tickets/1/combustible/25_0/descargar',
                    ]
                ],
            ],
            'tempData' => [],
            'activeEquipmentUnitKeys' => ['10:0'],
            'previousViewComments' => [],
            'canAdvance' => true,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('Tabla combustible (CSV)', $html);
        $this->assertStringContainsString('/modulos/tickets/1/combustible/25_0/descargar', $html);
        $this->assertStringContainsString('Descargar tabla-combustible.csv', $html);
        $this->assertStringContainsString('Descargar tabla CSV de combustible: Sensor combustible', $html);
    }

    public function test_vista_seven_displays_credential_report_download(): void
    {
        $html = view('vistas.vista_7', [
            'title' => 'Resumen Final del Ticket',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 7],
            'currentStep' => 7,
            'totalSteps' => 7,
            'readerMode' => false,
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'cotizacionesComentarios' => collect([]),
            'equipamiento' => [],
            'servicios' => [],
            'credentialServices' => [
                [
                    'detailId' => '10',
                    'label' => 'SERVICIO DE RASTREO GPS CORPORATIVO',
                    'platform' => 'Rastreo Segurtrack',
                ]
            ],
            'tempData' => [
                'credenciales' => [
                    '10' => [
                        'usuario' => 'usuario-prueba',
                        'clave' => 'clave-prueba',
                    ],
                ],
            ],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'activeEquipmentUnitKeys' => [],
            'previousViewComments' => [],
            'canAdvance' => true,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('Informe', $html);
        $this->assertStringContainsString('Descargar', $html);
        $this->assertStringContainsString('/modulos/tickets/1/credenciales/10/informe', $html);
        $this->assertStringContainsString('data-report-download', $html);
        $this->assertStringContainsString('credential-report-loading', $html);
    }

    public function test_vista_seven_only_displays_persisted_equipment_units(): void
    {
        $equipment = (object) [
            'iddetalleCotizacion' => 10,
            'cantidad' => 5,
            'producto' => 'Equipo',
            'imeis_seleccionados' => [
                0 => 'IMEI-1',
                1 => 'IMEI-2',
                2 => 'IMEI-3',
                3 => 'IMEI-4',
                4 => 'IMEI-5',
            ],
            'placas_seleccionadas' => [
                0 => 'ABC-101',
                1 => 'ABC-102',
                2 => 'ABC-103',
                3 => 'ABC-104',
                4 => 'ABC-105',
            ],
            'numeros_seleccionados' => [
                0 => '999111101',
                1 => '999111102',
                2 => '999111103',
                3 => '999111104',
                4 => '999111105',
            ],
            'planes_seleccionados' => [],
        ];

        $html = view('vistas.vista_7', [
            'title' => 'Resumen Final del Ticket',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 7],
            'currentStep' => 7,
            'totalSteps' => 7,
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'cotizacionesComentarios' => collect([]),
            'equipamiento' => [$equipment],
            'servicios' => [],
            'componentAssignments' => [
                'products' => [],
                'sensors' => [],
                'accessories' => [],
            ],
            'activeEquipmentUnitKeys' => ['10:0', '10:1'],
            'readerMode' => false,
            'canAdvance' => false,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('ABC-101', $html);
        $this->assertStringContainsString('ABC-102', $html);
        $this->assertStringNotContainsString('ABC-103', $html);
        $this->assertStringNotContainsString('ABC-104', $html);
        $this->assertStringNotContainsString('ABC-105', $html);
    }

    public function test_view_can_advance_only_when_it_has_data_to_process_or_confirm(): void
    {
        $service = new TicketsService();
        $incompleteAssignment = (object) [
            'iddetalleCotizacion' => 10,
            'cantidad' => 1,
            'imeis_seleccionados' => [],
            'placas_seleccionadas' => [],
            'numeros_seleccionados' => [],
            'operadores_seleccionados' => [],
        ];
        $completeAssignment = clone $incompleteAssignment;
        $completeAssignment->imeis_seleccionados = [0 => 'IMEI-10'];
        $completeAssignment->placas_seleccionadas = [0 => 'ABC-123'];
        $completeAssignment->numeros_seleccionados = [0 => '999111222'];
        $completeAssignment->operadores_seleccionados = [0 => '7'];
        $operatorCatalog = [(object) ['idoperador' => 7, 'nombre' => 'CLARO']];

        $this->assertTrue($service->canAdvanceView(1, [
            'equipamiento' => [$incompleteAssignment],
            'operadores' => $operatorCatalog,
        ], [
            'placas' => ['10' => ['ABC-123']],
        ]));
        $this->assertTrue($service->canAdvanceView(1, [
            'equipamiento' => [$incompleteAssignment],
            'operadores' => $operatorCatalog,
        ], [
            'placas' => ['10' => ['ABC-123']],
            'operadores' => ['10' => ['7']],
        ]));
        $this->assertTrue($service->canAdvanceView(2, [
            'equipamiento' => [$incompleteAssignment],
            'operadores' => $operatorCatalog,
        ]));
        $this->assertTrue($service->canAdvanceView(2, [
            'equipamiento' => [$completeAssignment],
            'operadores' => $operatorCatalog,
        ], [
            'imeis' => ['10' => ['IMEI-10']],
            'numeros' => ['10' => ['999111222']],
        ]));
        $multiOperatorData = [
            'equipamiento' => [$completeAssignment],
            'operadores' => [
                (object) ['idoperador' => 7, 'nombre' => 'MULTIOPERADOR'],
                (object) ['idoperador' => 8, 'nombre' => 'CLARO'],
            ],
        ];
        $this->assertTrue($service->hasMultiOperatorAssignment($multiOperatorData));
        $this->assertFalse($service->hasMultiOperatorAssignment($multiOperatorData, ['10' => ['8']]));
        $this->assertTrue($service->hasMultiOperatorAssignment($multiOperatorData, ['10' => ['7']]));
        $this->assertTrue($service->canAdvanceView(2, $multiOperatorData, [
            'imeis' => ['10' => ['IMEI-10']],
            'numeros' => ['10' => ['999111222']],
            'operadores' => ['10' => ['7']],
        ]));
        $this->assertTrue($service->canAdvanceView(2, $multiOperatorData, [
            'imeis' => ['10' => ['IMEI-10']],
            'numeros' => ['10' => ['999111222']],
            'operadores' => ['10' => ['8']],
        ]));
        $this->assertFalse($service->canAdvanceView(5, [
            'credentialServices' => [['detailId' => '10']],
            'equipamiento' => [$incompleteAssignment],
        ]));
        $this->assertTrue($service->canAdvanceView(5, [
            'credentialServices' => [['detailId' => '10']],
            'equipamiento' => [$completeAssignment],
        ]));
        $this->assertTrue($service->canAdvanceView(5, [
            'tempData' => ['cliente_nuevo' => false],
            'credentialServices' => [],
            'equipamiento' => [$completeAssignment],
        ]));
        $this->assertFalse($service->canAdvanceView(5, [
            'tempData' => ['cliente_nuevo' => true],
            'credentialServices' => [],
            'equipamiento' => [$completeAssignment],
        ]));
        $this->assertFalse($service->canAdvanceView(4, ['programmedAssignments' => [['detail_id' => 10]]]));
        $this->assertFalse($service->canAdvanceView(4, ['equipamiento' => [$incompleteAssignment]]));
        $this->assertTrue($service->canAdvanceView(4, ['equipamiento' => [$completeAssignment]]));
        $this->assertTrue($service->canAdvanceView(6, ['programmedAssignments' => [['detail_id' => 10]]]));
        $this->assertFalse($service->canAdvanceView(1, ['equipamiento' => []]));
        $this->assertFalse($service->canAdvanceView(2, ['equipamiento' => []]));
        $this->assertFalse($service->canAdvanceView(4, ['programmedAssignments' => []]));
        $this->assertFalse($service->canAdvanceView(5, ['credentialServices' => []]));
        $this->assertFalse($service->canAdvanceView(6, ['programmedAssignments' => []]));
        $this->assertFalse($service->canAdvanceView(8, ['equipamiento' => [(object) ['id' => 1]]]));
    }

    public function test_accessory_installation_advances_only_rows_marked_ready(): void
    {
        $service = new TicketsService();
        $viewData = [
            'quoteItems' => [(object) ['iddetalleCotizacion' => 10]],
            'existingVehicles' => [
                (object) ['placa' => 'ABC-123'],
                (object) ['placa' => 'XYZ-789'],
            ],
            'ticketContactId' => '11',
            'services' => [(object) ['assignment_key' => '10_unit_1']],
            'accessories' => [(object) ['assignment_key' => '11_unit_1']],
        ];
        $validSubmission = [
            'assignments' => [
                [
                    'vehicle_plate' => 'ABC-123',
                    'ready' => false,
                    'selected_items' => ['10_unit_1'],
                    'vehicle_programming' => [],
                ],
                [
                    'vehicle_plate' => 'XYZ-789',
                    'ready' => false,
                    'selected_items' => ['11_unit_1'],
                    'vehicle_programming' => [],
                ],
            ],
            'referencia_cliente' => [
                'fecha_inicio' => '2026-12-17T08:00',
                'fecha_fin' => '2026-12-17T18:00',
                'ubicacion' => 'Lima',
                'latitud' => '-12.04',
                'longitud' => '-77.03',
            ],
        ];

        $this->assertTrue($service->canAdvanceView(8, $viewData));
        $this->assertFalse($service->canAdvanceView(8, $viewData, $validSubmission));

        $validSubmission['assignments'][0]['ready'] = true;
        $validSubmission['assignments'][1]['ready'] = true;
        $this->assertTrue($service->canAdvanceView(8, $viewData, $validSubmission));

        $validSubmission['assignments'][1]['selected_items'] = [];
        $this->assertSame(
            'Faltan elementos de la cotización por asignar a un vehículo.',
            $service->accessoryInstallationAdvanceError($viewData, $validSubmission)
        );
        $validSubmission['assignments'][1]['selected_items'] = ['11_unit_1'];

        $validSubmission['assignments'][1]['vehicle_plate'] = 'ABC-123';
        $this->assertSame(
            'Cada fila debe tener una placa distinta.',
            $service->accessoryInstallationAdvanceError($viewData, $validSubmission)
        );
        $this->assertFalse($service->canAdvanceView(8, $viewData, $validSubmission));
        $validSubmission['assignments'][1]['vehicle_plate'] = 'XYZ-789';

        $validSubmission['assignments'][1]['ready'] = false;
        $validSubmission['assignments'][1]['selected_items'] = [];
        $this->assertFalse($service->canAdvanceView(8, $viewData, $validSubmission));
        $validSubmission['assignments'][1]['ready'] = true;
        $validSubmission['assignments'][1]['selected_items'] = ['11_unit_1'];

        $validSubmission['assignments'][0]['selected_items'] = [];
        $this->assertFalse($service->canAdvanceView(8, $viewData, $validSubmission));

        $validSubmission['assignments'][0]['selected_items'] = ['10_unit_1'];
        $validSubmission['assignments'][1]['selected_items'] = [];
        $this->assertFalse($service->canAdvanceView(8, $viewData, $validSubmission));
        $validSubmission['assignments'][1]['selected_items'] = ['11_unit_1'];
        $validSubmission['assignments'][0]['ready'] = true;
        $validSubmission['referencia_cliente']['ubicacion'] = '';
        $this->assertSame(
            'Falta completar ubicación y coordenadas generales en la referencia del cliente.',
            $service->accessoryInstallationAdvanceError($viewData, $validSubmission)
        );

        $validSubmission['referencia_cliente']['ubicacion'] = 'Lima';
        $validSubmission['referencia_cliente']['latitud'] = '-12.04';
        $validSubmission['referencia_cliente']['longitud'] = '-77.03';
        $validSubmission['referencia_cliente']['contacto_idcontacto'] = '11';
        $validSubmission['assignments'][0]['ready'] = false;
        $validSubmission['assignments'][1]['ready'] = true;
        $this->assertTrue($service->canAdvanceView(8, $viewData, $validSubmission));
        $validSubmission['assignments'][1]['ready'] = false;
        $this->assertSame(
            'Marca como Listo al menos un vehículo antes de continuar.',
            $service->accessoryInstallationAdvanceError($viewData, $validSubmission)
        );
    }

    public function test_accessory_installation_closure_requires_a_fully_finalized_summary(): void
    {
        $service = app(TicketsService::class);
        $viewData = [
            'operationFlow' => 'accessory_installation',
            'accessoryInstallationCanFinalize' => false,
        ];

        $this->assertFalse($service->canAdvanceView(13, $viewData));
        $viewData['accessoryInstallationCanFinalize'] = true;
        $this->assertTrue($service->canAdvanceView(13, $viewData));
        $this->assertFalse($service->canAdvanceView(13, [
            'operationFlow' => 'new_installation',
            'accessoryInstallationCanFinalize' => true,
        ]));
    }

    public function test_accessory_installation_view_nine_requires_unique_available_component_imeis(): void
    {
        $service = new TicketsService();
        $viewData = [
            'operationFlow' => 'accessory_installation',
            'accessoryInstallationDispatchRows' => [['vehicle_plate' => 'ABC-123']],
            'accessoryInstallationDispatchComponents' => [
                [
                    'detailId' => 21,
                    'unitIndex' => 1,
                    'vehicle_plate' => 'ABC-123',
                    'availableImeis' => ['SENSOR-IMEI-1'],
                ],
                [
                    'detailId' => 22,
                    'unitIndex' => 1,
                    'vehicle_plate' => 'XYZ-789',
                    'availableImeis' => ['ACCESSORY-IMEI-1', 'SENSOR-IMEI-1'],
                ],
            ],
        ];

        $this->assertTrue($service->canAdvanceView(9, $viewData));
        $this->assertSame(
            'Selecciona el IMEI de cada sensor y accesorio antes de confirmar.',
            $service->accessoryInstallationView9Error($viewData, [])
        );
        $this->assertSame(
            'Uno de los IMEI seleccionados ya no está disponible para ese sensor o accesorio.',
            $service->accessoryInstallationView9Error($viewData, [
                '21' => ['1' => 'NOT-AVAILABLE'],
                '22' => ['1' => 'ACCESSORY-IMEI-1'],
            ])
        );
        $this->assertSame(
            'IMEI duplicado. Selecciona un IMEI único.',
            $service->accessoryInstallationView9Error($viewData, [
                '21' => ['1' => 'SENSOR-IMEI-1'],
                '22' => ['1' => 'SENSOR-IMEI-1'],
            ])
        );
        $validImeis = [
            '21' => ['1' => 'SENSOR-IMEI-1'],
            '22' => ['1' => 'ACCESSORY-IMEI-1'],
        ];
        $this->assertNull($service->accessoryInstallationView9Error($viewData, $validImeis));
        $this->assertNull($service->accessoryInstallationView9Error(
            $viewData,
            ['21' => ['1' => 'SENSOR-IMEI-1']],
            ['ABC-123']
        ));
        $this->assertSame(
            'Selecciona el IMEI de cada sensor y accesorio antes de confirmar.',
            $service->accessoryInstallationView9Error(
                $viewData,
                [],
                ['ABC-123']
            )
        );
        $this->assertTrue($service->canAdvanceView(9, $viewData, [
            'operation_13_imeis' => $validImeis,
        ]));
        $this->assertFalse($service->canAdvanceView(9, [
            'operationFlow' => 'new_installation',
            'accessoryInstallationDispatchComponents' => $viewData['accessoryInstallationDispatchComponents'],
        ]));
    }

    public function test_vista_eight_renders_customer_quote_date_from_available_fields(): void
    {
        $customer = (object) [
            'fechaEmision' => '2026-12-17 10:00:00',
            'cliente_idcliente' => '20605306714',
            'razonSocial' => 'Cliente NIA',
            'correo' => 'nia@example.com',
            'telefono' => '999999999',
            'direccion' => 'Lima',
            'grupo_cliente_label' => 'No tiene grupo',
        ];
        $html = view('vistas.vista_8', [
            'title' => 'Instalación de nuevo accesorio',
            'ticket' => (object) ['idticket' => 321, 'tipoOperacion_idtipoOperacion' => 13],
            'vista' => (object) ['idvista' => 8],
            'currentStep' => 1,
            'totalSteps' => 6,
            'cotizaciones' => [$customer],
            'customer' => $customer,
            'clienteId' => '20605306714',
            'clienteTipo' => null,
            'location' => [],
            'operationData' => [],
            'assignmentRows' => [
                [
                    'vehicle_plate' => '',
                    'ready' => false,
                    'processed' => false,
                    'selected_items' => [],
                    'vehicle_programming' => [],
                ]
            ],
            'allAssignmentRows' => [],
            'existingVehicles' => collect(),
            'plans' => collect(),
            'services' => collect(),
            'sensors' => collect(),
            'accessories' => collect(),
            'canAdvance' => false,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'readerMode' => false,
            'errors' => new \Illuminate\Support\ViewErrorBag(),
        ])->render();

        $this->assertStringContainsString('17/12/2026', $html);
        $this->assertStringContainsString('20605306714', $html);
        $this->assertStringContainsString('custom-confirm-modal', $html);
        $this->assertStringContainsString('¿Estás seguro que deseas guardar y continuar con el proceso?', $html);
    }

    public function test_vista_nine_for_accessory_installation_only_renders_vehicle_and_component_imei_columns(): void
    {
        $viewData = [
            'title' => 'Despacho de mercadería',
            'ticket' => (object) ['idticket' => 13, 'tipoOperacion_idtipoOperacion' => 13],
            'vista' => (object) ['idvista' => 9],
            'currentStep' => 2,
            'totalSteps' => 3,
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-13',
                    'cliente_idcliente' => 'CLIENTE-13',
                ]
            ],
            'cotizacionesComentarios' => collect([]),
            'operationFlow' => 'accessory_installation',
            'previousViewComments' => [
                [
                    'name' => 'Configuración de accesorios',
                    'comment' => 'Comentario de Vista 8',
                ]
            ],
            'tempData' => [
                'operation_13' => [
                    'view_9' => ['selected_vehicle_plates' => ['ABC-123']],
                ],
            ],
            'accessoryInstallationDispatchError' => null,
            'accessoryInstallationDispatchRows' => [
                [
                    'vehicle_plate' => 'ABC-123',
                    'platform' => 'GPS',
                    'sensors' => [
                        [
                            'detailId' => 21,
                            'unitIndex' => 1,
                            'almacenId' => 31,
                            'product' => 'Sensor de temperatura',
                            'selectedImei' => '',
                            'availableImeis' => ['SENSOR-IMEI-1'],
                        ]
                    ],
                    'accessories' => [
                        [
                            'detailId' => 22,
                            'unitIndex' => 1,
                            'almacenId' => 32,
                            'product' => 'Accesorio de seguridad',
                            'selectedImei' => '',
                            'availableImeis' => ['ACCESSORY-IMEI-1'],
                        ]
                    ],
                ],
                [
                    'vehicle_plate' => 'XYZ-789',
                    'platform' => 'GPS',
                    'sensors' => [],
                    'accessories' => [],
                ],
            ],
            'canAdvance' => true,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'readerMode' => false,
        ];
        $html = view('vistas.vista_9', $viewData)->render();
        $partialHtml = view('vistas.vista_9', ['partialMode' => true] + $viewData)->render();

        $this->assertStringContainsString('Vehículo', $html);
        $this->assertStringContainsString('Comentario de Configuración de accesorios', $html);
        $this->assertStringContainsString('Comentario de Vista 8', $html);
        $this->assertStringContainsString('Plataforma', $html);
        $this->assertStringContainsString('IMEI sensor 1', $html);
        $this->assertStringContainsString('IMEI accesorio 1', $html);
        $this->assertStringContainsString('data-dispatch-row-select', $html);
        $this->assertMatchesRegularExpression(
            '/name="operation_13_selected_plates\[\]"\s+value="ABC-123"[^>]*checked/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/name="operation_13_selected_plates\[\]"\s+value="XYZ-789"[^>]*checked/',
            $html
        );
        $this->assertStringContainsString('Comentario / Observaciones *', $html);
        $this->assertStringContainsString('tom-select tom-select--compact', $html);
        $this->assertStringContainsString(
            'data-options-refresh-url="' . route('modules.tickets.assignment-options', ['ticketId' => 13, 'vistaId' => 9]) . '"',
            $html
        );
        $this->assertStringContainsString('data-refresh-device-id="31"', $html);
        $this->assertStringContainsString('data-refresh-device-id="32"', $html);
        $this->assertStringNotContainsString('>Producto</th>', $html);
        $this->assertStringNotContainsString('>Operador</th>', $html);
        $this->assertStringNotContainsString('>Número telefónico</th>', $html);
        $this->assertStringNotContainsString('>IMEI</th>', $html);
        $this->assertStringContainsString('data-nia-partial-locked-row="true"', $partialHtml);
        $this->assertMatchesRegularExpression(
            '/<input type="hidden" name="operation_13_selected_plates\[\]" value="ABC-123">/',
            $partialHtml
        );
        $this->assertMatchesRegularExpression(
            '/data-row-completion-item[^>]*disabled/',
            $partialHtml
        );
        $this->assertMatchesRegularExpression(
            '/name="operation_13_imeis\[21\]\[1\]"[^>]*disabled/',
            $partialHtml
        );
    }

    public function test_accessory_installation_persists_ready_state_per_row(): void
    {
        $service = new TicketsService();
        $persist = new \ReflectionMethod($service, 'persistAccessoryInstallationView8');
        $tempData = $persist->invoke($service, Request::create('/', 'POST', [
            'assignments' => [
                [
                    'vehicle_plate' => 'ABC-123',
                    'ready' => '1',
                    'selected_items' => ['10_unit_1'],
                    'vehicle_programming' => [
                        'contacto_idcontacto' => '22',
                        'contacto_especifico' => '1',
                    ],
                ],
                [
                    'vehicle_plate' => 'XYZ-789',
                    'selected_items' => [],
                    'vehicle_programming' => [
                        'contacto_especifico' => '0',
                    ],
                ],
            ],
            'referencia_cliente' => [
                'fecha_inicio' => '2026-12-17T08:00',
                'fecha_fin' => '2026-12-17T18:00',
                'ubicacion' => 'Lima',
                'latitud' => '-12.04',
                'longitud' => '-77.03',
                'contacto_idcontacto' => '11',
            ],
        ]), [], '11');

        $this->assertTrue(data_get($tempData, 'operation_13.view_8.assignments.0.ready'));
        $this->assertFalse(data_get($tempData, 'operation_13.view_8.assignments.1.ready'));
        $this->assertSame(
            '22',
            data_get($tempData, 'operation_13.view_8.assignments.0.vehicle_programming.contacto_idcontacto')
        );
        $this->assertSame(
            '0',
            data_get($tempData, 'operation_13.view_8.assignments.1.vehicle_programming.contacto_especifico')
        );
        $this->assertSame(
            '22',
            data_get($tempData, 'operation_13.view_8.vehicle_configurations.0.contacto_idcontacto')
        );
        $this->assertSame(
            '11',
            data_get($tempData, 'operation_13.view_8.vehicle_configurations.1.contacto_idcontacto')
        );
        $this->assertSame(
            '11',
            data_get($tempData, 'operation_13.view_8.location.contacto_idcontacto')
        );
        $this->assertSame(
            '22',
            data_get($tempData, 'operation_13.view_8.vehicle_configurations.0.contacto_idcontacto')
        );
        $this->assertNotSame(
            data_get($tempData, 'operation_13.view_8.location.contacto_idcontacto'),
            data_get($tempData, 'operation_13.view_8.vehicle_configurations.0.contacto_idcontacto')
        );
        $this->assertSame(
            'Lima',
            data_get($tempData, 'operation_13.view_8.vehicle_configurations.1.ubicacion')
        );
    }

    public function test_vista_six_payment_details_include_paid_installments_and_withholdings_only(): void
    {
        Storage::fake('public');
        $this->createQuotationPaymentSchema();
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'CT-001',
            'archivoPago' => 'comprobantes-pago/cxc/cotizacion.png',
        ]);
        DB::table('cuentasporcobrar')->insert([
            ['idcuentasPorCobrar' => 1, 'descripcion' => 'COTIZACION:CT-001', 'docReferencia' => 'F00178459'],
            ['idcuentasPorCobrar' => 2, 'descripcion' => 'COTIZACION:CT-002', 'docReferencia' => null],
        ]);
        DB::table('entidadbancaria')->insert([
            'identidadBancaria' => 1,
            'razonSocial' => 'Banco de prueba',
        ]);
        DB::table('formapago')->insert([
            'idformaPago' => 1,
            'detalle' => 'Transferencia',
        ]);
        DB::table('moneda')->insert([
            'idmoneda' => 1,
            'simbolo' => 'S/',
        ]);
        Storage::disk('public')->put('comprobantes-pago/cxc/primer-pago.png', 'proof');
        Storage::disk('public')->put('comprobantes-pago/cxc/retencion.png', 'proof');
        DB::table('bancos')->insert([
            ['idbancos' => 1, 'entidadBancaria_identidadBancaria' => 1, 'informacion' => 'Pago de cotización', 'tipoMov' => 'I', 'monto' => 250],
            ['idbancos' => 2, 'entidadBancaria_identidadBancaria' => 1, 'informacion' => 'Pago de cotización', 'tipoMov' => 'I', 'monto' => 150],
            ['idbancos' => 3, 'entidadBancaria_identidadBancaria' => 1, 'informacion' => 'Retención pagada | Depósito reportado', 'tipoMov' => 'T', 'monto' => 30],
            ['idbancos' => 4, 'entidadBancaria_identidadBancaria' => 1, 'informacion' => 'Pago anulado', 'tipoMov' => 'I', 'monto' => 80],
            ['idbancos' => 5, 'entidadBancaria_identidadBancaria' => 1, 'informacion' => 'Otro pago', 'tipoMov' => 'I', 'monto' => 500],
        ]);
        DB::table('detallecxc')->insert([
            ['iddetalleCXC' => 1, 'formaPago_idformaPago' => 1, 'cuentasPorCobrar_idcuentasPorCobrar' => 1, 'moneda_idmoneda' => 1, 'fechaPago' => '2026-10-07 10:15:00', 'bancos_idbancos' => 1, 'estado' => '1', 'descripcion' => 'Obs: Abono inicial'],
            ['iddetalleCXC' => 2, 'formaPago_idformaPago' => 1, 'cuentasPorCobrar_idcuentasPorCobrar' => 1, 'moneda_idmoneda' => 1, 'fechaPago' => '2026-10-08 10:15:00', 'bancos_idbancos' => 2, 'estado' => '1', 'descripcion' => 'Obs: Pago final'],
            ['iddetalleCXC' => 3, 'formaPago_idformaPago' => 1, 'cuentasPorCobrar_idcuentasPorCobrar' => 1, 'moneda_idmoneda' => 1, 'fechaPago' => '2026-10-09 10:15:00', 'bancos_idbancos' => 3, 'estado' => '1', 'descripcion' => 'Retención aplicada'],
            ['iddetalleCXC' => 4, 'formaPago_idformaPago' => 1, 'cuentasPorCobrar_idcuentasPorCobrar' => 1, 'moneda_idmoneda' => 1, 'fechaPago' => '2026-10-10 10:15:00', 'bancos_idbancos' => 4, 'estado' => '0', 'descripcion' => 'Pago anulado'],
            ['iddetalleCXC' => 5, 'formaPago_idformaPago' => 1, 'cuentasPorCobrar_idcuentasPorCobrar' => 1, 'moneda_idmoneda' => 1, 'fechaPago' => null, 'bancos_idbancos' => 4, 'estado' => '0', 'descripcion' => 'Cuota pendiente'],
            ['iddetalleCXC' => 6, 'formaPago_idformaPago' => 1, 'cuentasPorCobrar_idcuentasPorCobrar' => 2, 'moneda_idmoneda' => 1, 'fechaPago' => '2026-10-11 10:15:00', 'bancos_idbancos' => 5, 'estado' => '1', 'descripcion' => 'Otro pago'],
        ]);
        DB::table('evidenciapago')->insert([
            ['idevidenciaPago' => 1, 'fechaCarga' => '2026-10-07 10:15:00', 'archivo' => 'comprobantes-pago/cxc/primer-pago.png', 'bancos_idbancos' => 1],
            ['idevidenciaPago' => 2, 'fechaCarga' => '2026-10-09 10:15:00', 'archivo' => 'comprobantes-pago/cxc/retencion.png', 'bancos_idbancos' => 3],
        ]);

        $payments = (new TicketsService())->quotationPaymentDetails(['CT-001']);

        $this->assertCount(3, $payments);
        $firstPayment = $payments->firstWhere('description', 'Abono inicial');
        $finalPayment = $payments->firstWhere('description', 'Pago final');
        $withholding = $payments->firstWhere('movement_label', 'Retención');
        $this->assertSame('Transferencia', $firstPayment->payment_method);
        $this->assertSame('Banco de prueba', $firstPayment->bank_name);
        $this->assertSame('S/', $firstPayment->currency_symbol);
        $this->assertSame('F00178459', $firstPayment->reference_document);
        $this->assertStringEndsWith('/comprobantes-pago/cxc/primer-pago.png', $firstPayment->receipt_url);
        $this->assertStringEndsWith('/comprobantes-pago/cxc/cotizacion.png', $finalPayment->receipt_url);
        $this->assertSame('Depósito reportado', $withholding->description);
        $this->assertStringEndsWith('/comprobantes-pago/cxc/retencion.png', $withholding->receipt_url);
    }

    public function test_quotation_payment_details_use_legacy_cxc_and_quote_receipt_metadata(): void
    {
        Storage::fake('public');
        $this->createQuotationPaymentSchema();
        Storage::disk('public')->put('comprobantes-pago/cxc/legacy-quote.png', 'proof');
        Storage::disk('public')->put('comprobantes-pago/cxc/orphan-quote.png', 'proof');
        DB::table('cotizacion')->insert([
            [
                'nroCotizacion' => 'CT-LEGACY',
                'archivoPago' => 'comprobantes-pago/cxc/legacy-quote.png',
                'fechaPago' => '2026-10-12',
            ],
            [
                'nroCotizacion' => 'CT-ORPHAN',
                'archivoPago' => 'comprobantes-pago/cxc/orphan-quote.png',
                'fechaPago' => '2026-10-13',
            ],
        ]);
        DB::table('cuentasporcobrar')->insert([
            'idcuentasPorCobrar' => 1,
            'descripcion' => 'CXC de cotización CT-LEGACY',
        ]);
        DB::table('bancos')->insert([
            'idbancos' => 1,
            'entidadBancaria_identidadBancaria' => 1,
            'informacion' => 'Pago de cotización CT-LEGACY',
            'tipoMov' => 'I',
            'monto' => 84,
        ]);
        DB::table('detallecxc')->insert([
            'iddetalleCXC' => 1,
            'formaPago_idformaPago' => 1,
            'cuentasPorCobrar_idcuentasPorCobrar' => 1,
            'moneda_idmoneda' => 1,
            'fechaPago' => null,
            'bancos_idbancos' => 1,
            'estado' => '1',
            'descripcion' => null,
        ]);

        $payments = (new TicketsService())->quotationPaymentDetails(['CT-LEGACY', 'CT-ORPHAN']);
        $legacyPayment = $payments->firstWhere('quote_number', 'CT-LEGACY');
        $orphanPayment = $payments->firstWhere('quote_number', 'CT-ORPHAN');

        $this->assertCount(2, $payments);
        $this->assertSame('2026-10-12', $legacyPayment->paid_at);
        $this->assertSame(84.0, (float) $legacyPayment->amount);
        $this->assertSame('', $legacyPayment->description);
        $this->assertStringEndsWith('/comprobantes-pago/cxc/legacy-quote.png', $legacyPayment->receipt_url);
        $this->assertSame('2026-10-13', $orphanPayment->paid_at);
        $this->assertStringEndsWith('/comprobantes-pago/cxc/orphan-quote.png', $orphanPayment->receipt_url);
    }

    private function createQuotationPaymentSchema(): void
    {
        Schema::create('cotizacion', function (Blueprint $table): void {
            $table->string('nroCotizacion')->primary();
            $table->string('archivoPago')->nullable();
            $table->string('docReferencia')->nullable();
            $table->date('fechaPago')->nullable();
        });
        Schema::create('cuentasporcobrar', function (Blueprint $table): void {
            $table->increments('idcuentasPorCobrar');
            $table->string('descripcion');
            $table->string('docReferencia')->nullable();
            $table->dateTime('fechaCancelacion')->nullable();
        });
        Schema::create('detallecxc', function (Blueprint $table): void {
            $table->increments('iddetalleCXC');
            $table->integer('formaPago_idformaPago')->nullable();
            $table->integer('cuentasPorCobrar_idcuentasPorCobrar');
            $table->integer('moneda_idmoneda')->nullable();
            $table->dateTime('fechaPago')->nullable();
            $table->integer('bancos_idbancos')->nullable();
            $table->string('estado')->nullable();
            $table->string('descripcion')->nullable();
        });
        Schema::create('bancos', function (Blueprint $table): void {
            $table->increments('idbancos');
            $table->integer('entidadBancaria_identidadBancaria')->nullable();
            $table->string('informacion')->nullable();
            $table->string('tipoMov')->nullable();
            $table->decimal('monto', 10, 2)->nullable();
        });
        Schema::create('formapago', function (Blueprint $table): void {
            $table->increments('idformaPago');
            $table->string('detalle');
        });
        Schema::create('entidadbancaria', function (Blueprint $table): void {
            $table->increments('identidadBancaria');
            $table->string('razonSocial');
        });
        Schema::create('moneda', function (Blueprint $table): void {
            $table->increments('idmoneda');
            $table->string('simbolo');
        });
        Schema::create('evidenciapago', function (Blueprint $table): void {
            $table->increments('idevidenciaPago');
            $table->dateTime('fechaCarga');
            $table->string('archivo');
            $table->integer('bancos_idbancos');
        });
    }

    public function test_equipment_completion_and_advance_use_only_units_active_in_the_current_view(): void
    {
        $service = new TicketsService();
        $viewData = [
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'cantidad' => 2,
                    'imeis_seleccionados' => ['IMEI-1', 'IMEI-2'],
                    'placas_seleccionadas' => ['ABC-123', 'DEF-456'],
                    'numeros_seleccionados' => ['555-1111', '555-2222'],
                ]
            ],
            'tempData' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'activeEquipmentUnitKeys' => ['10:1'],
        ];

        $this->assertSame(['10:1'], $service->completeEquipmentUnitKeys($viewData));
        $this->assertTrue($service->canAdvanceView(2, $viewData));
        $viewData['activeEquipmentUnitKeys'] = [];
        $this->assertSame([], $service->completeEquipmentUnitKeys($viewData));
        $this->assertFalse($service->canAdvanceView(2, $viewData));
    }

    public function test_view_seven_requires_all_equipment_assignments_without_row_checkboxes(): void
    {
        $service = new TicketsService();
        $incomplete = (object) [
            'iddetalleCotizacion' => 10,
            'cantidad' => 2,
            'imeis_seleccionados' => ['IMEI-10'],
            'placas_seleccionadas' => ['ABC-123'],
            'numeros_seleccionados' => ['999111222'],
        ];
        $complete = clone $incomplete;
        $complete->imeis_seleccionados = ['IMEI-10', 'IMEI-11'];
        $complete->placas_seleccionadas = ['ABC-123', 'DEF-456'];
        $complete->numeros_seleccionados = ['999111222', '999111223'];

        $this->assertFalse($service->canAdvanceView(7, ['equipamiento' => [$incomplete]]));
        $this->assertTrue($service->canAdvanceView(7, ['equipamiento' => [$complete]]));
    }

    public function test_view_seven_can_finalize_when_all_remaining_units_were_excluded_in_view_six(): void
    {
        $this->assertTrue((new TicketsService())->canAdvanceView(7, [
            'activeEquipmentUnitKeys' => [],
            'tempData' => [
                'vista6_excluded_assignments' => [
                    '401|ABC-123' => [
                        'plate' => 'ABC-123',
                        'unit_keys' => ['10:0'],
                    ],
                ],
            ],
        ]));
    }

    public function test_excluded_view_six_rows_do_not_reserve_their_vehicle_plates(): void
    {
        $reservedPlates = TicketTempDataReservations::reservedPlatesFromTempData([
            (object) [
                'temp_data' => json_encode([
                    'placas' => [
                        '10' => ['ABC-123', 'DEF-456'],
                    ],
                    'vista6_excluded_assignments' => [
                        '401|ABC-123' => [
                            'plate' => 'ABC-123',
                            'unit_keys' => ['10:0'],
                        ],
                    ],
                ]),
            ],
        ]);

        $this->assertArrayNotHasKey('ABC-123', $reservedPlates);
        $this->assertArrayHasKey('DEF-456', $reservedPlates);
    }

    public function test_actions_partial_hides_save_button_when_view_has_no_data(): void
    {
        $html = view('vistas._actions', [
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 5],
            'actionLabel' => 'Guardar',
            'canAdvance' => false,
        ])->render();

        $this->assertStringContainsString('Cancelar', $html);
        $this->assertStringNotContainsString('Guardar', $html);
    }

    public function test_view_seven_actions_do_not_require_row_completion_selection(): void
    {
        $html = view('vistas._actions', [
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 7],
            'canAdvance' => true,
            'canSaveRowProgress' => true,
        ])->render();

        $this->assertSame(0, preg_match('/<button\b[^>]*\bdata-row-completion-submit\b/s', $html));
        $this->assertStringNotContainsString('name="row_completion_present"', $html);
    }

    public function test_annulled_ticket_shows_anulado_instead_of_an_action(): void
    {
        foreach ([true, false] as $canAttend) {
            $html = view('ticket.partials.actions-cell', [
                'row' => (object) ['idticket' => 1, 'estado' => 'Anulado'],
                'canAttend' => $canAttend,
            ])->render();

            $this->assertStringContainsString('Anulado', $html);
            $this->assertStringNotContainsString('Gestionar', $html);
            $this->assertStringNotContainsString('Seguimiento', $html);
        }
    }

    public function test_resolved_ticket_opens_permitted_views_from_purple_finalizado_action(): void
    {
        $html = view('ticket.partials.actions-cell', [
            'row' => (object) ['idticket' => 1, 'estado' => 'Resuelto'],
            'canAttend' => true,
        ])->render();

        $this->assertStringContainsString('Finalizado', $html);
        $this->assertStringNotContainsString('Gestionar', $html);
        $this->assertStringContainsString('data-ticket-vistas-toggle', $html);
        $this->assertStringContainsString('background-color: #7e22ce;', $html);
    }

    public function test_resolved_ticket_without_view_permission_remains_follow_up_only(): void
    {
        $html = view('ticket.partials.actions-cell', [
            'row' => (object) ['idticket' => 1, 'estado' => 'Resuelto'],
            'canAttend' => false,
        ])->render();

        $this->assertStringContainsString('Seguimiento', $html);
        $this->assertStringNotContainsString('data-ticket-vistas-toggle', $html);
    }

    public function test_actions_keep_advance_button_visible_on_views_one_and_two(): void
    {
        foreach ([1, 2] as $vistaId) {
            $html = view('vistas._actions', [
                'ticket' => (object) ['idticket' => 1],
                'vista' => (object) ['idvista' => $vistaId],
                'actionLabel' => 'Continuar',
                'canAdvance' => true,
            ])->render();

            $this->assertStringContainsString('Continuar', $html);
            $this->assertStringNotContainsString('data-advance-input-requirement', $html);
        }
    }

    public function test_reader_mode_hides_actions_and_shows_edit_only_when_allowed(): void
    {
        $actions = view('vistas._actions', [
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 1],
            'readerMode' => true,
            'canAdvance' => true,
        ])->render();
        $editAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canEditCompletedView' => true,
            'editUrl' => '/edit',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 2],
            'lockResource' => 'ticket.vista',
            'lockId' => '1:2',
        ])->render();
        $vistaFourEditAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canEditCompletedView' => true,
            'editUrl' => '/edit',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 4],
            'lockResource' => 'ticket.vista',
            'lockId' => '1:4',
        ])->render();
        $partialAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canAddPartial' => true,
            'canCorrectVista1Assignments' => true,
            'canCorrectVista2Assignments' => false,
            'canEditPartialCurrentData' => true,
            'canUpdateContactInPartial' => true,
            'partialUrl' => '/partial',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 2],
            'lockResource' => 'ticket.vista',
            'lockId' => '1:2',
            'nextRule' => null,
        ])->render();
        $vistaFourPartialAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canAddPartial' => true,
            'partialUrl' => '/partial',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 4],
            'lockResource' => 'ticket.vista',
            'lockId' => '1:4',
        ])->render();
        $vistaThreePartialAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canAddPartial' => true,
            'partialUrl' => '/partial',
            'returnedEquipmentUnits' => [
                '10:0' => [
                    'status' => 'returned',
                    'from_view' => 4,
                ],
            ],
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 3],
            'lockResource' => 'ticket.vista',
            'lockId' => '1:3',
        ])->render();
        $dispatchPartialAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canAddPartial' => true,
            'partialUrl' => '/partial?return_to=dispatch',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 2],
            'lockResource' => 'ticket.vista',
            'lockId' => '1:2',
            'nextRule' => (object) ['vista_idvista' => 3],
            'returnToDispatch' => true,
        ])->render();
        $readOnlyAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canEditCompletedView' => false,
            'editUrl' => '/edit',
        ])->render();
        $dispatchReturnUrl = route('modules.almacen.despacho.index');
        $dispatchReturnAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canEditCompletedView' => false,
            'ticketUrl' => $dispatchReturnUrl,
        ])->render();

        $this->assertStringNotContainsString('Cancelar', $actions);
        $this->assertStringNotContainsString('form-action-input', $actions);
        $this->assertStringContainsString('Editar', $editAction);
        $this->assertStringContainsString('data-ticket-reader-mode="edit"', $editAction);
        $this->assertStringContainsString("action === 'edit_save' && getRowCompletionCheckboxes().length > 0", $editAction);
        $this->assertStringContainsString(".filter((checkbox) => checkbox.form === form);", $editAction);
        $this->assertStringContainsString("ensureHiddenInput('row_completion_present', '1');", $editAction);
        $this->assertStringContainsString("link.dataset.vistaId === '4'", $vistaFourEditAction);
        $this->assertStringContainsString("returnButton.dataset.ticketReturn = 'true';", $vistaFourEditAction);
        $this->assertStringContainsString("form.dataset.returnRequested = 'true';", $vistaFourEditAction);
        $this->assertStringContainsString("window.handleVista3Return(form, returnButton)", $vistaFourEditAction);
        $this->assertStringContainsString("? 'Confirmar'", $editAction);
        $this->assertStringNotContainsString('Guardar cambios', $editAction);
        $this->assertStringContainsString('Volver', $editAction);
        $this->assertStringContainsString('data-ticket-reader-mode="partial"', $partialAction);
        $this->assertStringContainsString("link.dataset.vistaId === '4'", $vistaFourPartialAction);
        $this->assertStringContainsString("returnButton.dataset.ticketReturn = 'true';", $vistaFourPartialAction);
        $this->assertStringContainsString("form.dataset.returnRequested = 'true';", $vistaFourPartialAction);
        $this->assertStringContainsString("window.handleVista3Return(form, returnButton)", $vistaFourPartialAction);
        $this->assertStringContainsString("delete form.dataset.confirmed;", $vistaFourPartialAction);
        $this->assertStringContainsString('data-can-return-from-vista3="true"', $vistaThreePartialAction);
        $this->assertStringContainsString("link.dataset.vistaId === '3' && canReturnFromVista3", $vistaThreePartialAction);
        $this->assertStringContainsString("form.dataset.returnRequested = 'true';", $vistaThreePartialAction);
        $this->assertStringContainsString("window.handleVista3Return(form, returnButton)", $vistaThreePartialAction);
        $this->assertStringContainsString("returnButton.textContent = 'Devolver';", $vistaFourPartialAction);
        $this->assertStringContainsString('data-can-correct-vista1="true"', $partialAction);
        $this->assertStringContainsString('data-can-correct-vista2="false"', $partialAction);
        $this->assertStringContainsString('data-can-edit-current-data="true"', $partialAction);
        $this->assertStringContainsString('enablePartialMode(link);', $partialAction);
        $this->assertStringContainsString('partialFieldset.disabled = false;', $partialAction);
        $this->assertStringContainsString('canEditAssignment(control, link)', $partialAction);
        $this->assertStringContainsString("row.dataset.persistedUnit === 'true'", $partialAction);
        $this->assertStringContainsString('originalDisabled.get(control) === true', $partialAction);
        $this->assertStringContainsString('hasStoredValue && !canEditAssignment(control, link)', $partialAction);
        $this->assertStringContainsString('setControlDisabled(control, disabled);', $partialAction);
        $this->assertStringContainsString("Boolean(select.closest('fieldset[disabled]'))", $partialAction);
        $this->assertStringContainsString('initialSelectDisabled.get(control) === true', $partialAction);
        $this->assertStringContainsString('data-confirm-label="Confirmar datos pendientes"', $partialAction);
        $this->assertStringContainsString('data-confirm-label="Confirmar"', $dispatchPartialAction);
        $this->assertStringContainsString('event.preventDefault();', $partialAction);
        $this->assertStringContainsString('fieldset.disabled = false;', $partialAction);
        $this->assertStringContainsString('initialSelectDisabled.get(select)', $partialAction);
        $startModePosition = strpos($partialAction, 'const startMode');
        $enableWidgetsPosition = strpos($partialAction, 'enableReaderWidgets();', $startModePosition);
        $enablePartialPosition = strpos($partialAction, 'enablePartialMode(link);', $startModePosition);
        $this->assertNotFalse($enableWidgetsPosition);
        $this->assertNotFalse($enablePartialPosition);
        $this->assertTrue($enableWidgetsPosition < $enablePartialPosition);
        $this->assertStringContainsString('href="' . $dispatchReturnUrl . '"', $dispatchReturnAction);
        $this->assertStringContainsString('select.tomselect', $editAction);
        $this->assertStringContainsString('.leaflet-container', $editAction);
        $this->assertStringContainsString('[data-reference-map]', $readOnlyAction);
        $this->assertStringContainsString('document.addEventListener(\'DOMContentLoaded\', initialize', $readOnlyAction);
        $this->assertStringNotContainsString('Editar', $readOnlyAction);
        $this->assertStringNotContainsString('MutationObserver', view('vistas._reader_mode_action', [
            'readerMode' => false,
        ])->render());
    }

    public function test_view_two_shows_previous_vista_one_comment(): void
    {
        $html = view('vistas.vista_2', [
            'title' => 'Despacho de mercadería',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 2],
            'currentStep' => 2,
            'totalSteps' => 7,
            'clienteNuevo' => true,
            'previousViewComments' => [
                [
                    'name' => 'Asignación de placas y servicios',
                    'comment' => 'Observación guardada en Vista 1',
                ]
            ],
            'tempData' => [
                'comentario_vista1' => 'Observación guardada en Vista 1',
                'comentario_devolucion' => 'Completa el IMEI pendiente.',
            ],
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'equipamiento' => [],
        ])->render();

        $this->assertStringContainsString('<details', $html);
        $this->assertStringContainsString('Cliente Nuevo', $html);
        $this->assertStringContainsString('Comentario de Asignación de placas y servicios', $html);
        $this->assertStringContainsString('Observación guardada en Vista 1', $html);
        $this->assertStringContainsString('Observación de devolución', $html);
        $this->assertStringNotContainsString('name="comentario_devolucion"', $html);
        $this->assertStringContainsString('textarea id="comentario" name="comentario"', $html);
        $this->assertMatchesRegularExpression(
            '/<textarea id="comentario" name="comentario" rows="3"\s+required/',
            $html
        );
        $this->assertStringContainsString('Completa el IMEI pendiente.', $html);
        $this->assertStringContainsString("if (select.matches(':disabled')) instance.disable();", $html);
    }

    public function test_view_two_identifies_returned_row_and_allows_correcting_its_assignments(): void
    {
        $viewData = [
            'title' => 'Despacho de mercadería',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 2],
            'currentStep' => 2,
            'totalSteps' => 7,
            'clienteNuevo' => false,
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 100,
                    'cantidad' => 1,
                    'producto' => 'Equipo de prueba',
                    'availableImeis' => ['IMEI-NUEVO'],
                    'imeis_seleccionados' => ['IMEI-ANTERIOR'],
                    'placas_seleccionadas' => ['PLATE-1'],
                    'numeros_seleccionados' => ['555-ANTERIOR'],
                    'operadores_seleccionados' => ['1'],
                    'numeros_disponibles_por_operador' => ['1' => ['555-NUEVO']],
                    'planes_seleccionados' => [[]],
                ]
            ],
            'operadores' => [(object) ['idoperador' => 1, 'nombre' => 'Operador']],
            'servicios' => [],
            'componentAssignments' => [
                'products' => [
                    [
                        'detailId' => '201',
                        'unitIndex' => 1,
                        'equipmentDetailId' => '100',
                        'equipmentIndex' => 0,
                        'producto' => 'Producto de prueba',
                        'availableImeis' => ['PRODUCTO-NUEVO'],
                        'selectedImei' => 'PRODUCTO-ANTERIOR',
                    ]
                ],
                'sensors' => [
                    [
                        'detailId' => '202',
                        'unitIndex' => 1,
                        'equipmentDetailId' => '100',
                        'equipmentIndex' => 0,
                        'producto' => 'Sensor de prueba',
                        'availableImeis' => ['SENSOR-NUEVO'],
                        'selectedImei' => 'SENSOR-ANTERIOR',
                    ]
                ],
                'accessories' => [
                    [
                        'detailId' => '203',
                        'unitIndex' => 1,
                        'equipmentDetailId' => '100',
                        'equipmentIndex' => 0,
                        'producto' => 'Accesorio de prueba',
                        'availableImeis' => ['ACCESORIO-NUEVO'],
                        'selectedImei' => 'ACCESORIO-ANTERIOR',
                    ]
                ],
            ],
            'tempData' => [
                'comentario_devolucion' => 'Corregir IMEI y número.',
                'imeis' => ['100' => [0 => 'IMEI-ANTERIOR']],
                'placas' => ['100' => [0 => 'PLATE-1']],
                'numeros' => ['100' => [0 => '555-ANTERIOR']],
                'operadores' => ['100' => [0 => '1']],
                'planes' => ['100' => [0 => []]],
                'component_imeis' => [
                    '201' => [1 => 'PRODUCTO-ANTERIOR'],
                    '202' => [1 => 'SENSOR-ANTERIOR'],
                    '203' => [1 => 'ACCESORIO-ANTERIOR'],
                ],
            ],
            'returnedEquipmentUnits' => [
                '100:0' => [
                    'status' => 'returned',
                    'comment' => 'Corregir IMEI y número.',
                ],
            ],
            'partialMode' => true,
            'rowCompletionSelected' => [],
            'persistedUnits' => [],
            'canAdvance' => true,
            'canSaveRowProgress' => true,
            'rowCompletionTotal' => 1,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'lockResource' => 'ticket.vista',
            'lockId' => '1',
            'errors' => new \Illuminate\Support\MessageBag(),
        ];
        $html = view('vistas.vista_2', $viewData)->render();
        $this->assertMatchesRegularExpression(
            '/<textarea id="comentario" name="comentario" rows="3"\s+required(?![^>]*disabled)/',
            $html
        );
        $livePartialHtml = view('vistas.vista_2', array_merge($viewData, [
            'readerMode' => true,
            'canAddPartial' => true,
            'partialUrl' => '/partial',
            'canCorrectVista1Assignments' => true,
            'canCorrectVista2Assignments' => true,
            'partialMode' => false,
        ]))->render();

        $this->assertStringContainsString('Devuelto', $html);
        $this->assertStringContainsString('data-persisted-unit="false"', $html);
        $this->assertMatchesRegularExpression(
            '/<input type="checkbox" data-row-completion-item[^>]*value="100:0"[^>]*checked[^>]*disabled/',
            $html
        );
        $this->assertStringContainsString('Corregir IMEI y número.', $html);
        $this->assertStringContainsString('name="imeis[100][0]"', $html);
        $this->assertStringNotContainsString('name="imeis[100][0]" disabled', $html);
        $this->assertStringContainsString('name="numeros[100][0]"', $html);
        $this->assertStringContainsString('value="IMEI-ANTERIOR" selected>IMEI-ANTERIOR</option>', $html);
        $this->assertStringContainsString('style="width: 240px; min-width: 240px;">IMEI</th>', $html);
        $this->assertStringContainsString('.assignment-table-scroll .imei-input.tom-select--compact.ts-wrapper', $html);
        $this->assertStringContainsString('value="555-ANTERIOR" selected', $html);
        $this->assertStringContainsString('555-ANTERIOR', $html);
        $this->assertStringContainsString('data-phone-options=\'{"1":["555-NUEVO","555-ANTERIOR"]}\'', $html);
        $this->assertStringContainsString('value="PRODUCTO-ANTERIOR" selected>PRODUCTO-ANTERIOR</option>', $html);
        $this->assertStringContainsString('data-valid-imeis=\'["PRODUCTO-NUEVO","PRODUCTO-ANTERIOR"]\'', $html);
        $this->assertStringContainsString('value="SENSOR-ANTERIOR" selected>SENSOR-ANTERIOR</option>', $html);
        $this->assertStringContainsString('data-valid-imeis=\'["SENSOR-NUEVO","SENSOR-ANTERIOR"]\'', $html);
        $this->assertStringContainsString('value="ACCESORIO-ANTERIOR" selected>ACCESORIO-ANTERIOR</option>', $html);
        $this->assertStringContainsString('data-valid-imeis=\'["ACCESORIO-NUEVO","ACCESORIO-ANTERIOR"]\'', $html);
        $this->assertStringNotContainsString('name="placas[100][0]"', $html);
        $this->assertStringNotContainsString('name="placas[100][0]"', $livePartialHtml);

        $historyHtml = view('vistas.vista_2', array_merge($viewData, [
            'readerMode' => true,
            'showCompletedViewHistory' => true,
            'activeEquipmentUnitKeys' => [],
            'persistedUnits' => ['100:0'],
            'partialMode' => false,
        ]))->render();
        $this->assertStringContainsString('PLATE-1', $historyHtml);
    }

    public function test_partial_assignment_editor_allows_missing_values_and_locks_existing_values_outside_window(): void
    {
        $html = view('vistas._partial_assignment_editor', [
            'partialMode' => true,
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'cantidad' => 1,
                    'producto' => 'Equipo',
                    'availableImeis' => ['IMEI-NUEVO'],
                ],
            ],
            'tempData' => [
                'imeis' => ['10' => [0 => 'IMEI-ACTUAL']],
            ],
            'persistedUnits' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'numerosTelefonicos' => [],
            'vehiculos' => [],
            'operadores' => [],
            'canCorrectVista1Assignments' => false,
            'canCorrectVista2Assignments' => false,
        ])->render();

        $this->assertStringContainsString('Completar o corregir asignaciones', $html);
        $this->assertMatchesRegularExpression('/<select[^>]*name="imeis\[10\]\[0\]"[^>]*disabled/', $html);
        $this->assertStringContainsString('IMEI-ACTUAL', $html);
        $this->assertStringContainsString('IMEI-NUEVO', $html);
    }

    public function test_partial_assignment_editor_is_hidden_and_disabled_until_live_partial_mode_starts(): void
    {
        $html = view('vistas._partial_assignment_editor', [
            'readerMode' => true,
            'canAddPartial' => true,
            'partialMode' => false,
            'equipamiento' => [],
            'tempData' => [],
            'persistedUnits' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'numerosTelefonicos' => [],
            'vehiculos' => [],
            'operadores' => [],
        ])->render();

        $this->assertMatchesRegularExpression('/data-partial-assignment-editor\s+hidden/', $html);
        $this->assertStringContainsString('<fieldset data-partial-editor-fieldset disabled>', $html);
    }

    public function test_client_status_uses_vista_one_new_client_selection(): void
    {
        $newClient = view('vistas._client_status', ['clienteNuevo' => true])->render();
        $existingClient = view('vistas._client_status', ['clienteNuevo' => false])->render();

        $this->assertStringContainsString('Cliente Nuevo', $newClient);
        $this->assertStringContainsString('Cliente no es nuevo', $existingClient);
    }

    public function test_previous_view_comments_use_stage_names_and_preserve_flow_order(): void
    {
        $comments = (new TicketsService())->previousViewComments([
            'comentario_vista1' => 'Comentario inicial',
            'comentario' => 'Comentario de despacho',
            'comentario_vista3' => '   ',
            'comentario_vista4' => 'Comentario de recepción',
            'comentarios' => [
                2 => 'Comentario de carga',
                3 => 'Comentario de programación',
            ],
        ], [
            (object) ['vista_idvista' => 1, 'vista_nombre' => 'Asignación de placas y servicios'],
            (object) ['vista_idvista' => 2, 'vista_nombre' => 'Despacho de mercadería'],
            (object) ['vista_idvista' => 3, 'vista_nombre' => 'Confirmación de equipamiento'],
            (object) ['vista_idvista' => 4, 'vista_nombre' => 'Confirmación de recepción'],
            (object) ['vista_idvista' => 5, 'vista_nombre' => 'Carga en sistema'],
            (object) ['vista_idvista' => 6, 'vista_nombre' => 'Programación'],
        ]);

        $this->assertSame([
            ['name' => 'Asignación de placas y servicios', 'comment' => 'Comentario inicial'],
            ['name' => 'Despacho de mercadería', 'comment' => 'Comentario de despacho'],
            ['name' => 'Confirmación de recepción', 'comment' => 'Comentario de recepción'],
            ['name' => 'Carga en sistema', 'comment' => 'Comentario de carga'],
            ['name' => 'Programación', 'comment' => 'Comentario de programación'],
        ], $comments);
    }

    public function test_previous_accessory_installation_comments_are_shown_in_flow_order(): void
    {
        $comments = (new TicketsService())->previousViewComments([
            'operation_13' => [
                'view_8' => ['comment' => 'Comentario de configuración'],
                'view_9' => ['comment' => 'Comentario de despacho'],
                'view_10' => ['comment' => 'Comentario de revisión'],
                'view_11' => ['comment' => 'Comentario de carga'],
                'view_12' => ['comment' => 'Comentario de instalación'],
            ],
        ], [
            (object) ['vista_idvista' => 8, 'vista_nombre' => 'Configuración de accesorios'],
            (object) ['vista_idvista' => 9, 'vista_nombre' => 'Despacho de mercadería'],
            (object) ['vista_idvista' => 10, 'vista_nombre' => 'Confirmación de equipamiento'],
            (object) ['vista_idvista' => 11, 'vista_nombre' => 'Carga en sistema'],
            (object) ['vista_idvista' => 12, 'vista_nombre' => 'Instalación'],
        ]);

        $this->assertSame([
            ['name' => 'Configuración de accesorios', 'comment' => 'Comentario de configuración'],
            ['name' => 'Despacho de mercadería', 'comment' => 'Comentario de despacho'],
            ['name' => 'Confirmación de equipamiento', 'comment' => 'Comentario de revisión'],
            ['name' => 'Carga en sistema', 'comment' => 'Comentario de carga'],
            ['name' => 'Instalación', 'comment' => 'Comentario de instalación'],
        ], $comments);
    }

    public function test_vista_three_does_not_offer_return_when_some_equipment_data_is_missing(): void
    {
        $viewData = [
            'title' => 'Confirmación de equipamiento',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 3],
            'currentStep' => 3,
            'totalSteps' => 7,
            'partialMode' => true,
            'previousViewComments' => [
                [
                    'name' => 'Asignación de placas y servicios',
                    'comment' => 'Comentario inicial',
                ],
                [
                    'name' => 'Despacho de mercadería',
                    'comment' => 'Comentario de despacho',
                ],
            ],
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'producto' => 'Equipo de prueba',
                    'cantidad' => 1,
                    'imeis_seleccionados' => ['IMEI-10'],
                    'placas_seleccionadas' => ['ABC-123'],
                    'numeros_seleccionados' => [''],
                ]
            ],
            'showCompletedViewHistory' => true,
            'activeEquipmentUnitKeys' => [],
            'persistedUnits' => ['10:0'],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'tempData' => [
                'comentario_vista3' => 'Observación de Vista 3',
                'comentario_devolucion' => 'devolucion esta fallando el numero',
            ],
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'lockResource' => 'ticket.vista',
            'lockId' => '1',
        ];
        $html = view('vistas.vista_3', $viewData)->render();

        $this->assertStringNotContainsString('>Devolver</button>', $html);
        $tablePosition = strpos($html, '</table>');
        $commentsPosition = strpos($html, '<details');
        $this->assertNotFalse($tablePosition);
        $this->assertNotFalse($commentsPosition);
        $this->assertTrue($tablePosition < $commentsPosition);
        $this->assertStringContainsString('data-persisted-unit="true"', $html);
        $this->assertStringContainsString('#f0f9ff', $html);
        $this->assertStringContainsString('#fffbeb', $html);
        $this->assertMatchesRegularExpression(
            '/<textarea id="comentario" name="comentario" rows="3"\s+required/',
            $html
        );
        $this->assertStringContainsString('Observación de Vista 3</textarea>', $html);
        $this->assertStringContainsString('devolucion esta fallando el numero', $html);

        $viewData['returnedEquipmentUnits'] = [
            '10:0' => [
                'status' => 'returned',
                'from_view' => 4,
            ],
        ];
        $viewData['canAdvance'] = true;
        $returnedHtml = view('vistas.vista_3', $viewData)->render();
        $this->assertMatchesRegularExpression('/Devolver\s*<\/button>/', $returnedHtml);
        $this->assertStringContainsString("form.dataset.returnRequested === 'true'", $returnedHtml);
        $this->assertStringContainsString("window.handleVista3Return", $returnedHtml);
        $this->assertStringContainsString("document.readyState === 'loading'", $returnedHtml);
        $this->assertMatchesRegularExpression(
            '/<input type="checkbox" data-row-completion-item[^>]*value="10:0"(?![^>]*(?:checked|disabled))[^>]*>/',
            $returnedHtml
        );

        $viewData['tempData']['comentario_vista3'] = '';
        $partialHtml = view('vistas.vista_3', $viewData)->render();
        $this->assertMatchesRegularExpression(
            '/<textarea id="comentario" name="comentario" rows="3"\s+required(?![^>]*disabled)/',
            $partialHtml
        );
    }

    public function test_view_four_displays_the_vista_three_observation(): void
    {
        $html = view('vistas.vista_4', [
            'title' => 'Confirmación de recepción de equipo',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 4],
            'currentStep' => 4,
            'totalSteps' => 7,
            'previousViewComments' => [
                [
                    'name' => 'Confirmación de equipamiento',
                    'comment' => 'Validar los datos observados.',
                ]
            ],
            'cotizaciones' => [],
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'cantidad' => 1,
                    'producto' => 'Equipo de prueba',
                    'imeis_seleccionados' => ['IMEI-10'],
                    'placas_seleccionadas' => ['ABC-123'],
                    'numeros_seleccionados' => ['999111222'],
                    'planes_seleccionados' => [[]],
                ]
            ],
            'servicios' => [],
            'tempData' => [
                'comentario_vista3' => 'Validar los datos observados.',
                'comentario_vista4' => 'Equipo recibido conforme.',
            ],
            'canAdvance' => true,
            'actionLabel' => 'Confirmar',
            'actionValue' => 'complete',
            'showCompletedViewHistory' => true,
            'activeEquipmentUnitKeys' => [],
            'persistedUnits' => ['10:0'],
            'errors' => new \Illuminate\Support\MessageBag(),
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'lockResource' => 'ticket.vista',
            'lockId' => '1',
        ])->render();

        $this->assertStringContainsString('Comentario de Confirmación de equipamiento', $html);
        $this->assertStringContainsString('Validar los datos observados.', $html);
        $this->assertMatchesRegularExpression(
            '/<textarea\s+id="comentario"\s+name="comentario"\s+rows="3"[^>]*required/',
            $html
        );
        $this->assertStringContainsString('Equipo recibido conforme.', $html);
        $this->assertStringContainsString('data-persisted-unit="true"', $html);
        $this->assertStringContainsString('¿Deseas confirmar las filas marcadas? Las filas no marcadas quedarán pendientes.', $html);
        $this->assertStringContainsString('¿Estás seguro que deseas devolver los equipos seleccionados?', $html);
        $this->assertStringContainsString("checkbox.form === form", $html);
        $this->assertStringContainsString("['edit_save', 'partial_save'].includes(currentAction)", $html);
        $this->assertStringContainsString("'No'", $html);
        $this->assertStringContainsString('data-ticket-return', $html);
        $this->assertStringNotContainsString('>Devolver</button>', $html);
        $this->assertStringContainsString('Confirmar', $html);
        $formStart = strpos($html, '<form id="ticket-flow-form" method="POST" action="/advance" data-lock-action="ticket.vista" data-allow-empty-row-selection="true" class="mt-6">');
        $commentField = strpos($html, 'id="comentario"');
        $actionField = strpos($html, 'id="form-action-input"');
        $formEnd = strpos($html, '</form>', $formStart);
        $this->assertNotFalse($formStart);
        $this->assertNotFalse($commentField);
        $this->assertNotFalse($actionField);
        $this->assertNotFalse($formEnd);
        $this->assertTrue($formStart < $commentField && $commentField < $actionField && $actionField < $formEnd);
    }

    public function test_vista_four_partial_mode_unchecks_pending_persisted_row(): void
    {
        $html = view('vistas.vista_4', [
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 4],
            'currentStep' => 4,
            'totalSteps' => 7,
            'cotizaciones' => [],
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'cantidad' => 1,
                    'producto' => 'Equipo de prueba',
                    'imeis_seleccionados' => ['IMEI-10'],
                    'placas_seleccionadas' => ['ABC-123'],
                    'numeros_seleccionados' => ['999111222'],
                    'planes_seleccionados' => [[]],
                ]
            ],
            'servicios' => [],
            'tempData' => [],
            'partialMode' => true,
            'rowCompletionSelected' => [],
            'activeEquipmentUnitKeys' => ['10:0'],
            'persistedUnits' => ['10:0'],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'canAdvance' => false,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'lockResource' => 'ticket.vista',
            'lockId' => '1',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertMatchesRegularExpression(
            '/<input type="checkbox" data-row-completion-item[^>]*value="10:0"(?![^>]*(?:checked|disabled))[^>]*>/',
            $html
        );
    }

    public function test_vista_four_partial_mode_shows_returned_row_as_read_only(): void
    {
        $html = view('vistas.vista_4', [
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 4],
            'currentStep' => 4,
            'totalSteps' => 7,
            'cotizaciones' => [],
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'cantidad' => 1,
                    'producto' => 'Equipo de prueba',
                    'imeis_seleccionados' => ['IMEI-10'],
                    'placas_seleccionadas' => ['ABC-123'],
                    'numeros_seleccionados' => ['999111222'],
                    'planes_seleccionados' => [[]],
                ]
            ],
            'servicios' => [],
            'tempData' => [
                'comentario_devolucion_vista4' => 'Corregir la placa.',
            ],
            'returnedEquipmentUnits' => [
                '10:0' => [
                    'status' => 'returned',
                    'from_view' => 4,
                ],
            ],
            'partialMode' => true,
            'rowCompletionSelected' => [],
            'activeEquipmentUnitKeys' => ['10:0'],
            'persistedUnits' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'canAdvance' => false,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'lockResource' => 'ticket.vista',
            'lockId' => '1',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('Devuelto', $html);
        $this->assertStringContainsString('Corregir la placa.', $html);
        $this->assertMatchesRegularExpression(
            '/<input type="checkbox" data-row-completion-item[^>]*value="10:0"[^>]*disabled/',
            $html
        );
    }

    public function test_vista_six_shows_saved_programming_in_completed_history(): void
    {
        $html = view('vistas.vista_6', [
            'title' => 'Confirmación de realización y pruebas',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 6],
            'currentStep' => 6,
            'totalSteps' => 7,
            'readerMode' => true,
            'showCompletedViewHistory' => true,
            'canEditCompletedView' => false,
            'canAddPartial' => false,
            'ticketUrl' => '/tickets',
            'lockResource' => 'ticket.vista',
            'lockId' => '1:6',
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'cotizacionesComentarios' => collect([]),
            'clienteNuevo' => false,
            'programmedAssignments' => [
                [
                    'completion_key' => '10|ABC-123',
                    'detail_id' => 1,
                    'service_id' => 10,
                    'service_name' => 'Servicio histórico',
                    'plate' => 'ABC-123',
                    'image_path' => 'gestion/history.jpg',
                    'phone_number' => '999111222',
                    'vehicle_brand' => 'Marca',
                    'vehicle_model' => 'Modelo',
                    'start' => '2026-12-01 10:00:00',
                    'end' => '2026-12-01 11:00:00',
                    'location' => 'Lima',
                    'coordinates' => '',
                    'observation' => 'Instalación completada',
                    'status' => 'Finalizado',
                    'technicians' => [],
                    'devices' => [],
                ]
            ],
            'readyEquipmentUnitKeys' => [],
            'activeProgrammedAssignmentKeys' => [],
            'persistedProgrammedAssignmentKeys' => ['10|ABC-123'],
            'rowCompletionSelected' => [],
            'tempData' => [],
            'previousViewComments' => [],
            'programmedOperation' => ['status_label' => 'Finalizado'],
            'canAdvance' => false,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('Historial de servicios registrados en esta gestión.', $html);
        $this->assertStringContainsString('Servicio histórico', $html);
        $this->assertStringContainsString('ABC-123', $html);
        $this->assertStringContainsString('Ver imagen', $html);
        $this->assertStringContainsString('color:#fff!important;font-size:14px;font-weight:600;', $html);
        $this->assertStringContainsString('data-vehicle-image-preview-trigger', $html);
        $this->assertStringNotContainsString('name="assignment_status[', $html);
        $this->assertStringNotContainsString('La programación está pendiente', $html);
    }

    public function test_vista_six_marks_persisted_unit_as_confirmed_without_row_selection(): void
    {
        $html = view('vistas.vista_6', [
            'title' => 'Confirmación de realización y pruebas',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 6],
            'currentStep' => 6,
            'totalSteps' => 7,
            'readerMode' => true,
            'showCompletedViewHistory' => false,
            'showRowConfirmationStatus' => true,
            'canEditCompletedView' => false,
            'canAddPartial' => false,
            'ticketUrl' => '/tickets',
            'lockResource' => 'ticket.vista',
            'lockId' => '1:6',
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'cotizacionesComentarios' => collect([]),
            'clienteNuevo' => false,
            'programmedAssignments' => [[
                'completion_key' => '10|ABC-123',
                'unit_key' => '100:0',
                'detail_id' => 1,
                'service_id' => 10,
                'service_name' => 'Servicio enviado',
                'plate' => 'ABC-123',
                'vehicle_brand' => 'Marca',
                'vehicle_model' => 'Modelo',
                'phone_number' => '999111222',
                'start' => '2026-12-22 09:00:00',
                'end' => '2026-12-22 10:00:00',
                'location' => 'Lima',
                'coordinates' => '',
                'observation' => '',
                'status' => 'Finalizado',
                'technicians' => [],
                'devices' => [],
            ]],
            'readyEquipmentUnitKeys' => [],
            'activeProgrammedAssignmentKeys' => ['10|ABC-123'],
            'persistedProgrammedAssignmentKeys' => [],
            'rowCompletionSelected' => [],
            'rowCompletionSaved' => false,
            'tempData' => ['persisted_units' => ['100:0' => '2026-12-22 10:00:00']],
            'previousViewComments' => [],
            'programmedOperation' => ['status_label' => 'Finalizado'],
            'canAdvance' => false,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('aria-label="Confirmado"', $html);
        $this->assertStringNotContainsString('aria-label="Pendiente de confirmar"', $html);
    }

    public function test_vista_six_shows_active_assignments_in_process_and_finalized(): void
    {
        session()->flash('error', 'No se pudo guardar el estado del servicio.');

        $html = view('vistas.vista_6', [
            'title' => 'Confirmación de realización y pruebas',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 6],
            'currentStep' => 6,
            'totalSteps' => 7,
            'readerMode' => false,
            'showCompletedViewHistory' => false,
            'canEditCompletedView' => false,
            'canAddPartial' => false,
            'ticketUrl' => '/tickets',
            'lockResource' => 'ticket.vista',
            'lockId' => '1:6',
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'cotizacionesComentarios' => collect([]),
            'clienteNuevo' => false,
            'programmedAssignments' => [
                [
                    'completion_key' => '10|ABC-123',
                    'detail_id' => 1,
                    'service_id' => 10,
                    'service_name' => 'Servicio en proceso',
                    'services_with_quantity' => [[
                        'name' => 'Servicio en proceso',
                        'quantity' => 2,
                    ]],
                    'plate' => 'ABC-123',
                    'start' => '2026-12-11 10:00:00',
                    'end' => '2026-12-11 11:00:00',
                    'location' => 'Lima',
                    'observation' => '',
                    'status' => 'En proceso',
                    'fuel_csv_pending' => true,
                    'technicians' => [],
                    'devices' => [],
                ],
                [
                    'completion_key' => '11|XYZ-789',
                    'detail_id' => 2,
                    'service_id' => 11,
                    'service_name' => 'Servicio finalizado',
                    'plate' => 'XYZ-789',
                    'image_path' => 'gestion/vehicle.jpg',
                    'start' => '2026-12-10 10:00:00',
                    'end' => '2026-12-10 11:00:00',
                    'location' => 'Lima',
                    'observation' => '',
                    'status' => 'Finalizado',
                    'technicians' => [],
                    'devices' => [],
                ],
                [
                    'completion_key' => '12|XYZ-789',
                    'detail_id' => 3,
                    'service_id' => 12,
                    'service_name' => 'Otro servicio del mismo vehículo',
                    'plate' => 'XYZ-789',
                    'image_path' => '',
                    'start' => '2026-12-10 12:00:00',
                    'end' => '2026-12-10 13:00:00',
                    'location' => 'Lima',
                    'observation' => '',
                    'status' => 'En proceso',
                    'technicians' => [],
                    'devices' => [],
                ],
                [
                    'completion_key' => '13|LMN-456',
                    'detail_id' => 4,
                    'service_id' => 13,
                    'service_name' => 'Servicio finalizado de otro vehículo',
                    'plate' => 'LMN-456',
                    'start' => '2026-12-10 12:00:00',
                    'end' => '2026-12-10 13:00:00',
                    'location' => 'Lima',
                    'observation' => '',
                    'status' => 'Finalizado',
                    'technicians' => [],
                    'devices' => [],
                ],
                [
                    'completion_key' => '14|LMN-456',
                    'detail_id' => 5,
                    'service_id' => 14,
                    'service_name' => 'Servicio en proceso del mismo vehículo',
                    'plate' => 'LMN-456',
                    'start' => '2026-12-10 13:00:00',
                    'end' => '2026-12-10 14:00:00',
                    'location' => 'Lima',
                    'observation' => '',
                    'status' => 'En proceso',
                    'technicians' => [],
                    'devices' => [],
                ],
            ],
            'readyEquipmentUnitKeys' => [],
            'activeProgrammedAssignmentKeys' => ['10|ABC-123', '11|XYZ-789', '12|XYZ-789', '13|LMN-456', '14|LMN-456'],
            'persistedProgrammedAssignmentKeys' => [],
            'rowCompletionSelected' => ['11|XYZ-789', '13|LMN-456'],
            'tempData' => [],
            'previousViewComments' => [],
            'programmedOperation' => ['status_label' => 'En proceso'],
            'canAdvance' => true,
            'actionLabel' => 'Continuar',
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('Servicio en proceso', $html);
        $this->assertStringContainsString('Cantidad: 2', $html);
        $this->assertStringContainsString('Servicio finalizado', $html);
        $this->assertStringContainsString('En proceso', $html);
        $this->assertStringContainsString('Finalizado', $html);
        $this->assertStringContainsString('name="assignment_status[10|ABC-123]"', $html);
        $this->assertStringContainsString('Falta cargar el CSV de combustible.', $html);
        $this->assertMatchesRegularExpression(
            '/<option value="2"[^>]*disabled[^>]*>Finalizado<\/option>/',
            $html
        );
        $this->assertStringContainsString('name="assignment_status[11|XYZ-789]"', $html);
        $this->assertStringContainsString('>Comentario</th>', $html);
        $this->assertStringContainsString('data-assignment-comment-trigger', $html);
        $this->assertStringContainsString('data-assignment-comment-modal', $html);
        $this->assertStringContainsString('excluirse cuando confirmes la Vista 6', $html);
        $this->assertStringContainsString('data-save-assignment-comment', $html);
        $this->assertStringContainsString('vista6_exclusion_comments[${assignmentKey}]', $html);
        $this->assertStringContainsString("style.setProperty('background-color', '#dcfce7', 'important')", $html);
        $this->assertStringNotContainsString('modules.tickets.vista6.comment', $html);
        $this->assertStringContainsString('data-assignment-status-select', $html);
        $this->assertStringContainsString('data-vehicle-image-dropzone', $html);
        $this->assertStringContainsString('Imagen obligatoria para guardar este equipamiento.', $html);
        $this->assertStringContainsString('const missingImageCard = imageCards.find', $html);
        $this->assertStringContainsString("input.required = canUploadImage && selectedPlatesForForm().has(card.dataset.unitKey || card.dataset.plate || '')", $html);
        $this->assertStringContainsString("input.addEventListener('invalid'", $html);
        $this->assertStringContainsString("status.classList.remove('text-slate-500');", $html);
        $this->assertStringContainsString("status.classList.add('text-danger');", $html);
        $this->assertStringContainsString('es obligatoria para continuar.', $html);
        $this->assertStringContainsString('justify-content:space-between;gap:8px;', $html);
        $this->assertStringContainsString('margin-left:auto;flex:0 0 auto;', $html);
        $this->assertStringContainsString('name="vehicle_images[LMN-456]"', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/<input[^>]*name="vehicle_images\[LMN-456\]"[^>]*disabled/',
            $html
        );
        $this->assertStringContainsString('data-remove-vehicle-image', $html);
        $this->assertStringContainsString('data-pending-vehicle-image-link', $html);
        $this->assertStringContainsString('Vista previa de la imagen', $html);
        $this->assertStringContainsString('z-index:2147483647!important', $html);
        $this->assertStringContainsString('width:fit-content', $html);
        $this->assertStringContainsString('max-width:min(900px, calc(100vw - 32px))', $html);
        $this->assertStringContainsString('max-height:min(700px, calc(100vh - 32px))', $html);
        $this->assertStringContainsString('height:9rem;min-height:9rem;max-height:9rem', $html);
        $this->assertStringContainsString('height:72px;max-height:72px', $html);
        $this->assertStringContainsString('document.body.appendChild(imagePreviewModal)', $html);
        $this->assertStringContainsString("imagePreviewModal.style.display = 'flex'", $html);
        $this->assertStringContainsString('Se habilitará al finalizar este equipamiento.', $html);
        $this->assertStringContainsString('Se habilitará cuando este equipamiento esté Finalizado.', $html);
        $this->assertStringNotContainsString('todos los servicios del vehículo', $html);
        $this->assertStringContainsString("document.querySelectorAll('[data-assignment-status-select]')", $html);
        $this->assertStringContainsString("dropzone.addEventListener('drop'", $html);
        $this->assertStringContainsString("document.addEventListener('paste'", $html);
        $this->assertStringContainsString("card.addEventListener('mouseenter'", $html);
        $this->assertStringNotContainsString("dropzone.addEventListener('paste'", $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('Ver imagen', $html);
        $this->assertStringNotContainsString('name="vehicle_images[XYZ-789]"', $html);
        preg_match('/<article\b[^>]*data-plate="XYZ-789"[\s\S]*?<\/article>/', $html, $savedImageCard);
        $this->assertNotEmpty($savedImageCard);
        $this->assertStringContainsString('data-vehicle-image-preview-trigger', $savedImageCard[0]);
        $this->assertStringNotContainsString('data-remove-vehicle-image', $savedImageCard[0]);
        preg_match_all('/<article[^>]*data-vehicle-image-card/', $html, $vehicleImageCards);
        $this->assertCount(3, $vehicleImageCards[0]);
        $this->assertMatchesRegularExpression(
            '/<textarea\s+id="comentario"\s+name="comentario"\s+rows="3"\s+required/',
            $html
        );
        $this->assertStringContainsString('data-initial-status="2"', $html);
        $this->assertStringContainsString('data-vista6-status-submit', $html);
        $this->assertMatchesRegularExpression(
            '/name="assignment_status\[10\|ABC-123\]"[^>]*style="background-color: #fef3c7; color: #92400e; border-color: #d97706;"/',
            $html
        );
        $this->assertStringContainsString('No se pudo guardar el estado del servicio.', $html);
        $this->assertStringContainsString('La programación ya está registrada.', $html);
        $this->assertStringNotContainsString('La programación está pendiente; si quiere continuar, debe estar programada.', $html);
        $this->assertStringContainsString('role="alert"', $html);
        $this->assertMatchesRegularExpression(
            '/name="row_completion\[6\]\[\]" value="10\|ABC-123"[^>]*disabled/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/name="row_completion\[6\]\[\]" value="11\|XYZ-789"[^>]*disabled/',
            $html
        );
        $serviceHeaderPosition = strpos($html, '>Servicio</th>');
        $statusHeaderPosition = strpos($html, '>Estado</th>');
        $dateHeaderPosition = strpos($html, '>Fecha</th>');
        $this->assertNotFalse($serviceHeaderPosition);
        $this->assertNotFalse($statusHeaderPosition);
        $this->assertNotFalse($dateHeaderPosition);
        $this->assertTrue($serviceHeaderPosition < $statusHeaderPosition);
        $this->assertTrue($statusHeaderPosition < $dateHeaderPosition);
    }

    public function test_vista_six_keeps_saved_comment_readable_in_history_mode(): void
    {
        $html = view('vistas.vista_6', [
            'title' => 'Confirmación de realización y pruebas',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 6],
            'currentStep' => 6,
            'totalSteps' => 7,
            'readerMode' => true,
            'showCompletedViewHistory' => true,
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                    'razonSocial' => 'Cliente de prueba',
                ],
            ],
            'cotizacionesComentarios' => collect([]),
            'clienteNuevo' => false,
            'programmedAssignments' => [
                [
                    'completion_key' => '11|XYZ-789',
                    'plate' => 'XYZ-789',
                    'service_name' => 'Servicio excluido',
                    'status' => 'En proceso',
                    'location' => '',
                    'observation' => '',
                    'devices' => [],
                    'technicians' => [],
                ],
            ],
            'tempData' => [
                'vista6_excluded_assignments' => [
                    '11|XYZ-789' => [
                        'comment' => 'El cliente ya no requiere este servicio.',
                    ],
                ],
            ],
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('<a href="#" role="button"', $html);
        $this->assertStringContainsString('data-assignment-comment-trigger', $html);
        $this->assertStringContainsString('data-assignment-comment-readonly="true"', $html);
        $this->assertStringContainsString('Comentario guardado', $html);
        $this->assertStringContainsString('data-assignment-comment="El cliente ya no requiere este servicio."', $html);
        $this->assertStringContainsString('assignmentCommentText.readOnly = readOnly;', $html);
        $this->assertStringContainsString("event.key !== ' '", $html);
    }

    public function test_view_five_keeps_persisted_rows_visible_in_completed_history(): void
    {
        $html = view('vistas.vista_5', [
            'title' => 'Confirmación de carga en sistema',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 5],
            'currentStep' => 5,
            'totalSteps' => 7,
            'readerMode' => true,
            'showCompletedViewHistory' => true,
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'cotizacionesComentarios' => collect([]),
            'clienteNuevo' => false,
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'cantidad' => 1,
                    'producto' => 'Equipo histórico',
                    'imeis_seleccionados' => ['IMEI-10'],
                    'placas_seleccionadas' => ['ABC-123'],
                    'numeros_seleccionados' => ['999111222'],
                    'planes_seleccionados' => [[]],
                ]
            ],
            'servicios' => [],
            'credentialServices' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'tempData' => [],
            'activeEquipmentUnitKeys' => [],
            'persistedUnits' => ['10:0'],
            'rowCompletionSelected' => [],
            'previousViewComments' => [],
            'canAdvance' => false,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'lockResource' => 'ticket.vista',
            'lockId' => '1:5',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('data-persisted-unit="true"', $html);
        $this->assertStringContainsString('ABC-123', $html);
        $this->assertStringNotContainsString('Tabla combustible (CSV)', $html);
    }

    public function test_view_five_keeps_fuel_row_selectable_without_csv(): void
    {
        $html = view('vistas.vista_5', [
            'title' => 'Confirmación de carga en sistema',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 5],
            'currentStep' => 5,
            'totalSteps' => 7,
            'readerMode' => false,
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'cotizacionesComentarios' => collect([]),
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'cantidad' => 1,
                    'producto' => 'Equipo',
                    'imeis_seleccionados' => ['IMEI-10'],
                    'placas_seleccionadas' => ['ABC-123'],
                    'numeros_seleccionados' => ['999111222'],
                    'planes_seleccionados' => [[]],
                ]
            ],
            'servicios' => [],
            'credentialServices' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'fuelCsvByEquipmentUnit' => [
                '10:0' => [
                    [
                        'key' => '25_0',
                        'label' => 'Sensor combustible',
                        'fileName' => null,
                        'downloadUrl' => null,
                    ]
                ],
            ],
            'activeEquipmentUnitKeys' => ['10:0'],
            'tempData' => ['row_completion_pending' => [5 => ['10:0']]],
            'persistedUnits' => [],
            'rowCompletionSelected' => [],
            'previousViewComments' => [],
            'canAdvance' => true,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'lockResource' => 'ticket.vista',
            'lockId' => '1:5',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertMatchesRegularExpression(
            '/<input[^>]*data-fuel-csv-pending="true"[^>]*>/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<input[^>]*data-fuel-csv-pending="true"[^>]*disabled[^>]*>/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<input[^>]*data-fuel-csv-pending="true"[^>]*checked[^>]*>/',
            $html
        );
        $this->assertStringContainsString('CSV pendiente', $html);
    }

    public function test_view_five_shows_fuel_csv_upload_and_download_for_required_components(): void
    {
        $html = view('vistas.vista_5', [
            'title' => 'Confirmación de carga en sistema',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 5],
            'currentStep' => 5,
            'totalSteps' => 7,
            'readerMode' => false,
            'cotizaciones' => [
                (object) [
                    'nroCotizacion' => 'COT-1',
                    'cliente_idcliente' => 'CLIENTE-1',
                ]
            ],
            'cotizacionesComentarios' => collect([]),
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'cantidad' => 1,
                    'producto' => 'Equipo',
                    'imeis_seleccionados' => ['IMEI-10'],
                    'placas_seleccionadas' => ['ABC-123'],
                    'numeros_seleccionados' => ['999111222'],
                    'planes_seleccionados' => [[]],
                ]
            ],
            'servicios' => [],
            'credentialServices' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'fuelCsvByEquipmentUnit' => [
                '10:0' => [
                    [
                        'key' => '25_0',
                        'label' => 'Sensor combustible',
                        'fileName' => 'tabla.csv',
                        'downloadUrl' => '/tickets/1/combustible/25_0/descargar',
                    ]
                ],
            ],
            'activeEquipmentUnitKeys' => ['10:0'],
            'tempData' => [],
            'persistedUnits' => [],
            'rowCompletionSelected' => [],
            'previousViewComments' => [],
            'canAdvance' => true,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'lockResource' => 'ticket.vista',
            'lockId' => '1:5',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('Tabla combustible (CSV)', $html);
        $this->assertStringContainsString('name="combustible_csv[25_0]"', $html);
        $this->assertStringContainsString('data-fuel-file-loaded="true"', $html);
        $this->assertStringContainsString('const syncFuelRow', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('/tickets/1/combustible/25_0/descargar', $html);
        $this->assertMatchesRegularExpression(
            '/<input[^>]*data-fuel-csv-pending="false"[^>]*>/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<input[^>]*data-fuel-csv-pending="false"[^>]*disabled[^>]*>/',
            $html
        );
    }

    public function test_nia_fuel_csv_requirements_are_grouped_by_assigned_plate(): void
    {
        $requirements = (new TicketFuelCsvService())->niaRequirements([
            'allAssignmentRows' => [
                [
                    'vehicle_plate' => 'ABC-123',
                    'selected_items' => ['25_unit_1', '26_unit_1'],
                ],
                [
                    'vehicle_plate' => 'XYZ-789',
                    'selected_items' => ['25_unit_1'],
                ]
            ],
            'sensors' => [
                (object) [
                    'assignment_key' => '25_unit_1',
                    'tipo_nombre' => 'Sensor de COMBUSTIBLE',
                    'producto' => 'Sensor combustible',
                ],
                (object) [
                    'assignment_key' => '26_unit_1',
                    'tipo_nombre' => 'Sensor de temperatura',
                    'producto' => 'Sensor temperatura',
                ]
            ],
            'accessories' => [
                (object) [
                    'assignment_key' => '27_unit_2',
                    'tipo_nombre' => 'Accesorio combustible',
                    'producto' => 'Accesorio combustible',
                ]
            ],
        ]);

        $this->assertCount(2, $requirements);
        $this->assertSame(['ABC-123', 'XYZ-789'], array_column($requirements, 'plate'));
        $this->assertSame(['25_1', '25_1'], array_column($requirements, 'key'));
    }

    public function test_view_eleven_displays_nia_fuel_csv_controls(): void
    {
        $viewData = [
            'title' => 'Confirmación de carga en sistema',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 11],
            'currentStep' => 11,
            'totalSteps' => 13,
            'readerMode' => false,
            'operationFlow' => 'accessory_installation',
            'clienteNuevo' => true,
            'cotizaciones' => [
                (object) [
                    'fechaEmision' => '2026-12-17 12:23:00',
                    'cliente_idcliente' => '20133932730',
                    'razonSocial' => 'AUTOMOTORES MOPAL S.A.',
                    'correo' => 'cliente@example.com',
                    'telefono' => '963251478',
                    'direccion' => 'HUANUCO',
                    'grupo_cliente_label' => '',
                ]
            ],
            'cotizacionesComentarios' => collect([(object) ['comentario' => 'vehiculo1, vehiculo2']]),
            'accessoryInstallationReviewRows' => [
                [
                    'vehicle_plate' => 'ABC-123',
                    'platform' => 'Plataforma',
                    'services' => ['SERVICIO TÉCNICO: INSTALACIÓN POR PUNTO'],
                    'sensors' => [
                        [
                            'product' => 'Sensor combustible',
                            'selectedImei' => 'IMEI-25',
                        ]
                    ],
                    'accessories' => [],
                ]
            ],
            'fuelCsvByPlate' => [
                'ABC-123' => [
                    [
                        'key' => '25_1',
                        'label' => 'Sensor combustible',
                        'fileName' => 'tabla.csv',
                        'downloadUrl' => '/modulos/tickets/1/combustible/25_1/descargar',
                    ]
                ],
            ],
            'tempData' => [
                'operation_13' => [
                    'view_11' => ['selected_vehicle_plates' => ['ABC-123']],
                ],
            ],
            'canAdvance' => true,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ];
        $html = view('vistas.vista_11', $viewData)->render();
        $partialHtml = view('vistas.vista_11', ['partialMode' => true] + $viewData)->render();

        $this->assertStringContainsString('Información de la Cotización', $html);
        $this->assertSame(1, substr_count($html, 'Información de la Cotización'));
        $this->assertStringContainsString('Cliente Nuevo', $html);
        $this->assertStringContainsString('AUTOMOTORES MOPAL S.A.', $html);
        $this->assertStringContainsString('vehiculo1, vehiculo2', $html);
        $this->assertStringContainsString('Resumen de Asignaciones', $html);
        $this->assertStringContainsString('>Servicios</th>', $html);
        $this->assertStringContainsString('SERVICIO TÉCNICO: INSTALACIÓN POR PUNTO', $html);
        $this->assertStringContainsString('Sensores / IMEI', $html);
        $this->assertStringContainsString('Accesorios / IMEI', $html);
        $this->assertStringContainsString('Tabla combustible (CSV)', $html);
        $this->assertStringContainsString('name="combustible_csv[25_1]"', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
        $this->assertStringContainsString('name="operation_13_selected_plates[]"', $html);
        $this->assertMatchesRegularExpression(
            '/name="operation_13_selected_plates\[\]"\s+value="ABC-123"[^>]*checked/',
            $html
        );
        $this->assertStringContainsString('accent-color:#c71010!important', $html);
        $this->assertMatchesRegularExpression(
            '/<input[^>]*data-fuel-csv-pending="false"[^>]*>/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<input[^>]*data-fuel-csv-pending="false"[^>]*disabled[^>]*>/',
            $html
        );
        $this->assertStringContainsString('data-nia-partial-locked-row="true"', $partialHtml);
        $this->assertStringContainsString(
            '<input type="hidden" form="ticket-flow-form" name="operation_13_selected_plates[]" value="ABC-123">',
            $partialHtml
        );
        $this->assertMatchesRegularExpression(
            '/<input[^>]*name="operation_13_selected_plates\[\]"[^>]*disabled[^>]*>/',
            $partialHtml
        );
        $this->assertMatchesRegularExpression(
            '/<input type="file"[^>]*name="combustible_csv\[25_1\]"[^>]*disabled[^>]*>/',
            $partialHtml
        );
    }

    public function test_view_eleven_marks_missing_nia_fuel_csv_but_allows_plate_selection(): void
    {
        $html = view('vistas.vista_11', [
            'title' => 'Confirmación de carga en sistema',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 11],
            'currentStep' => 11,
            'totalSteps' => 13,
            'readerMode' => false,
            'operationFlow' => 'accessory_installation',
            'accessoryInstallationReviewRows' => [
                [
                    'vehicle_plate' => 'ABC-123',
                    'platform' => 'Plataforma',
                    'sensors' => [
                        [
                            'product' => 'Sensor combustible',
                            'selectedImei' => 'IMEI-25',
                        ]
                    ],
                    'accessories' => [],
                ]
            ],
            'fuelCsvByPlate' => [
                'ABC-123' => [
                    [
                        'key' => '25_1',
                        'label' => 'Sensor combustible',
                        'fileName' => null,
                        'downloadUrl' => null,
                    ]
                ],
            ],
            'tempData' => [
                'operation_13' => [
                    'view_10' => ['selected_vehicle_plates' => ['ABC-123']],
                ],
            ],
            'canAdvance' => true,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('CSV pendiente', $html);
        $this->assertMatchesRegularExpression(
            '/<input[^>]*data-fuel-csv-pending="true"[^>]*>/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<input[^>]*data-fuel-csv-pending="true"[^>]*disabled[^>]*>/',
            $html
        );
        $this->assertStringNotContainsString('checkbox.disabled = !ready', $html);
    }

    public function test_view_ten_allows_selecting_nia_vehicles_to_continue_partially(): void
    {
        $html = view('vistas.vista_10', [
            'title' => 'Confirmación del despacho',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 10],
            'currentStep' => 10,
            'totalSteps' => 13,
            'readerMode' => false,
            'operationFlow' => 'accessory_installation',
            'cotizaciones' => [
                (object) [
                    'fechaEmision' => '2026-12-17 12:23:00',
                    'cliente_idcliente' => '20133932730',
                    'razonSocial' => 'AUTOMOTORES MOPAL S.A.',
                    'correo' => 'cliente@example.com',
                    'telefono' => '963251478',
                    'direccion' => 'HUANUCO',
                    'grupo_cliente_label' => '',
                ]
            ],
            'cotizacionesComentarios' => collect([(object) ['comentario' => 'vehiculo1, vehiculo2']]),
            'accessoryInstallationReviewRows' => [
                [
                    'vehicle_plate' => 'ABC-123',
                    'platform' => 'Plataforma',
                    'services' => ['SERVICIO TÉCNICO: INSTALACIÓN POR PUNTO'],
                    'sensors' => [
                        [
                            'product' => 'Sensor de temperatura',
                            'selectedImei' => 'SENSOR-IMEI-1',
                        ]
                    ],
                    'accessories' => [
                        [
                            'product' => 'Alarma',
                            'selectedImei' => 'ACCESSORY-IMEI-1',
                        ]
                    ],
                ]
            ],
            'tempData' => [
                'operation_13' => [
                    'view_10' => ['selected_vehicle_plates' => ['ABC-123']],
                ],
            ],
            'canAdvance' => true,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('Información de la Cotización', $html);
        $this->assertSame(1, substr_count($html, 'Información de la Cotización'));
        $this->assertStringContainsString('Datos del Cliente', $html);
        $this->assertStringContainsString('AUTOMOTORES MOPAL S.A.', $html);
        $this->assertStringContainsString('Comentarios de la Cotización', $html);
        $this->assertStringContainsString('vehiculo1, vehiculo2', $html);
        $this->assertStringContainsString('Resumen de Asignaciones', $html);
        $this->assertStringContainsString('>Servicios</th>', $html);
        $this->assertStringContainsString('SERVICIO TÉCNICO: INSTALACIÓN POR PUNTO', $html);
        $this->assertStringContainsString('name="operation_13_selected_plates[]"', $html);
        $this->assertMatchesRegularExpression(
            '/name="operation_13_selected_plates\[\]"\s+value="ABC-123"[^>]*checked/',
            $html
        );
        $this->assertStringContainsString('data-row-completion-toggle', $html);
        $this->assertStringContainsString('Sensores / IMEI', $html);
        $this->assertStringContainsString('Accesorios / IMEI', $html);
        $this->assertStringContainsString('Sensor de temperatura', $html);
        $this->assertStringContainsString('SENSOR-IMEI-1', $html);
        $this->assertStringContainsString('Alarma', $html);
        $this->assertStringContainsString('ACCESSORY-IMEI-1', $html);
        $this->assertStringContainsString('accent-color:#c71010!important', $html);
        $this->assertStringContainsString('Los demás quedarán pendientes', $html);
    }

    public function test_view_twelve_renders_service_level_statuses_and_completion_checkboxes(): void
    {
        $html = view('vistas.vista_12', [
            'title' => 'Instalación',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 12],
            'currentStep' => 12,
            'totalSteps' => 13,
            'readerMode' => false,
            'operationFlow' => 'accessory_installation',
            'cotizaciones' => [
                (object) [
                    'fechaEmision' => '2026-01-15 10:30:00',
                    'cliente_idcliente' => '12345678',
                    'razonSocial' => 'Cliente NIA',
                    'correo' => 'cliente@example.test',
                    'telefono' => '999888777',
                    'direccion' => 'Av. Principal 123',
                    'grupo_cliente_label' => 'Corporativo',
                ]
            ],
            'cotizacionesComentarios' => collect([(object) ['comentario' => 'Instalar accesorios en unidad existente']]),
            'clienteNuevo' => true,
            'accessoryInstallationScheduledRows' => [
                [
                    'completion_key' => '21|ABC-123',
                    'plate' => 'ABC-123',
                    'service_name' => 'Instalación',
                    'category' => 'accesorio',
                    'devices' => [['identifier' => 'IMEI-21']],
                    'status' => 'Finalizado',
                    'status_value' => '2',
                ],
                [
                    'completion_key' => '22|ABC-123',
                    'plate' => 'ABC-123',
                    'service_name' => 'Configuración',
                    'category' => 'servicio',
                    'devices' => [],
                    'status' => 'En proceso',
                    'status_value' => '2',
                    'fuel_csv_pending' => true,
                ]
            ],
            'tempData' => [
                'operation_13' => [
                    'view_12' => [
                        'selected_completion_keys' => ['21|ABC-123'],
                    ],
                ],
            ],
            'canAdvance' => true,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertSame(2, substr_count($html, 'name="row_completion[12][]"'));
        $this->assertStringNotContainsString('name="operation_13_selected_plates[]"', $html);
        $this->assertMatchesRegularExpression(
            '/name="row_completion\[12\]\[\]"\s+value="21\|ABC-123"[^>]*checked/',
            $html
        );
        $this->assertStringContainsString('name="assignment_status[21|ABC-123]"', $html);
        $this->assertStringContainsString('name="assignment_status[22|ABC-123]"', $html);
        $this->assertStringContainsString('Falta cargar el CSV de combustible en Vista 11.', $html);
        $this->assertStringContainsString('accent-color:#c71010!important', $html);
        $this->assertStringContainsString('Marcar o desmarcar todas las filas finalizadas', $html);
        $this->assertStringContainsString('Información de la Cotización', $html);
        $this->assertSame(1, substr_count($html, 'Información de la Cotización'));
        $this->assertStringContainsString('Datos del Cliente', $html);
        $this->assertStringContainsString('Cliente NIA', $html);
        $this->assertStringContainsString('Instalar accesorios en unidad existente', $html);
        $this->assertStringContainsString('Cliente Nuevo', $html);
        $this->assertStringContainsString('rounded-3xl', $html);
    }

    public function test_view_thirteen_displays_nia_quote_and_final_installation_summary(): void
    {
        $html = view('vistas.vista_13', [
            'title' => 'Resumen Final',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 13],
            'currentStep' => 13,
            'totalSteps' => 13,
            'readerMode' => false,
            'operationFlow' => 'accessory_installation',
            'cotizaciones' => [
                (object) [
                    'fechaEmision' => '2026-01-15 10:30:00',
                    'cliente_idcliente' => '12345678',
                    'razonSocial' => 'Cliente NIA',
                    'correo' => 'cliente@example.test',
                    'telefono' => '999888777',
                    'direccion' => 'Av. Principal 123',
                    'grupo_cliente_label' => 'Corporativo',
                ]
            ],
            'cotizacionesComentarios' => collect([(object) ['comentario' => 'Instalar accesorios en unidad existente']]),
            'clienteNuevo' => true,
            'accessoryInstallationScheduledRows' => [
                [
                    'plate' => 'ABC-123',
                    'service_name' => 'Instalación de accesorio',
                    'devices' => [['identifier' => 'IMEI-21']],
                    'status' => 'Finalizado',
                ]
            ],
            'fuelCsvByPlate' => [],
            'canAdvance' => true,
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'errors' => new \Illuminate\Support\MessageBag(),
        ])->render();

        $this->assertStringContainsString('Información de la Cotización', $html);
        $this->assertSame(1, substr_count($html, 'Información de la Cotización'));
        $this->assertStringContainsString('Datos del Cliente', $html);
        $this->assertStringContainsString('Cliente NIA', $html);
        $this->assertStringContainsString('Instalar accesorios en unidad existente', $html);
        $this->assertStringContainsString('Cliente Nuevo', $html);
        $this->assertStringContainsString('ABC-123', $html);
        $this->assertStringContainsString('IMEI-21', $html);
        $this->assertStringContainsString('Resumen de instalación', $html);
        $this->assertStringContainsString('rounded-3xl', $html);
    }

    public function test_fuel_csv_requirements_cover_each_assigned_combustible_sensor_or_accessory_unit(): void
    {
        $requirements = (new TicketFuelCsvService())->requirements([
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'placas_seleccionadas' => [0 => 'ABC-123'],
                ]
            ],
            'tempData' => [],
            'componentAssignments' => [
                'sensors' => [
                    [
                        'key' => '25_0',
                        'detailId' => '25',
                        'unitIndex' => 0,
                        'equipmentDetailId' => '10',
                        'equipmentIndex' => 0,
                        'tipo_nombre' => 'Sensor de COMBUSTIBLE',
                        'producto' => 'Sensor 1',
                    ],
                    [
                        'key' => '26_0',
                        'detailId' => '26',
                        'unitIndex' => 0,
                        'equipmentDetailId' => '10',
                        'equipmentIndex' => 0,
                        'tipo_nombre' => 'Sensor de temperatura',
                        'producto' => 'Sensor 2',
                    ]
                ],
                'accessories' => [
                    [
                        'key' => '27_1',
                        'detailId' => '27',
                        'unitIndex' => 1,
                        'equipmentDetailId' => '10',
                        'equipmentIndex' => 0,
                        'tipo_nombre' => 'Accesorio combustible',
                        'producto' => 'Sensor 3',
                    ]
                ],
            ],
        ]);

        $this->assertSame(['25_0', '27_1'], array_column($requirements, 'key'));
        $this->assertSame(['10:0', '10:0'], array_column($requirements, 'equipmentUnitKey'));
        $this->assertSame(['ABC-123', 'ABC-123'], array_column($requirements, 'plate'));
    }

    public function test_resolve_cliente_data_uses_razon_social_and_idcliente_when_available(): void
    {
        $service = new TicketsService();

        $result = $service->resolveClienteData((object) [
            'cliente_idcliente' => 'C001',
            'razonSocial' => 'Empresa ABC',
            'nombreComercial' => 'ABC S.A.',
        ]);

        $this->assertSame('Empresa ABC', $result['nombre_cliente']);
        $this->assertSame('C001', $result['doc_cliente']);
    }

    public function test_resolve_cliente_data_falls_back_to_commercial_name_when_razon_social_is_empty(): void
    {
        $service = new TicketsService();

        $result = $service->resolveClienteData((object) [
            'cliente_idcliente' => 'C002',
            'razonSocial' => '',
            'nombreComercial' => 'Negocio XYZ',
        ]);

        $this->assertSame('Negocio XYZ', $result['nombre_cliente']);
        $this->assertSame('C002', $result['doc_cliente']);
    }

    public function test_build_credential_services_returns_one_row_per_distinct_assigned_plan(): void
    {
        $service = new TicketsService();
        $method = new \ReflectionMethod($service, 'buildCredentialServices');
        $result = $method->invoke($service, [
            (object) ['iddetalleCotizacion' => 10, 'tipo_nombre' => 'Plan', 'producto' => 'Rastreo GPS', 'periodo' => null, 'plataforma' => 'Segurtrack'],
            (object) ['iddetalleCotizacion' => 11, 'tipo_nombre' => 'Plan', 'producto' => 'Copiloto', 'periodo' => null, 'plataforma' => 'Copiloto'],
            (object) ['iddetalleCotizacion' => 12, 'tipo_nombre' => 'Servicio', 'producto' => 'Instalación', 'periodo' => null, 'plataforma' => 'General'],
        ], [
            '100' => [0 => ['10_1', '10_2', '12_1']],
            '101' => [0 => ['10_3', '11_1']],
        ]);

        $this->assertSame([
            ['detailId' => '10', 'label' => 'Rastreo GPS', 'platform' => 'Segurtrack'],
            ['detailId' => '11', 'label' => 'Copiloto', 'platform' => 'Copiloto'],
        ], $result);
    }

    public function test_persist_temp_session_stamps_credentials_at_view_save_time(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->unsignedBigInteger('tipoOperacion_idtipoOperacion')->nullable();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert(['idticket' => 1, 'temp_data' => '{}']);
        Carbon::setTestNow('2026-11-10 14:30:00');

        try {
            $request = Request::create('/', 'POST', [
                'credenciales' => [
                    '10' => ['usuario' => 'cliente.gps', 'clave' => 'clave-segura-1'],
                ],
            ]);
            $result = (new TicketsService())->persistTempSession($request, 5, 'ticket_temp_1', 1, 'operador');

            $this->assertSame('2026-11-10 14:30:00', $result['credenciales']['10']['fechaCreacion']);
            $this->assertSame('2026-11-10 14:30:00', json_decode(DB::table('ticket')->where('idticket', 1)->value('temp_data'), true)['credenciales']['10']['fechaCreacion']);
        } finally {
            Carbon::setTestNow();
            Schema::dropIfExists('ticket');
        }
    }

    public function test_existing_credential_for_same_client_and_plan_is_reused(): void
    {
        Schema::dropIfExists('credenciales');
        Schema::dropIfExists('serviciocliente');
        Schema::create('serviciocliente', function (Blueprint $table): void {
            $table->unsignedInteger('idservicioCliente')->primary();
            $table->string('cliente_idcliente');
            $table->unsignedInteger('almacen_idalmacen');
        });
        Schema::create('credenciales', function (Blueprint $table): void {
            $table->unsignedInteger('idcredenciales')->primary();
            $table->string('cliente_idcliente');
            $table->unsignedInteger('servicioCliente_idservicioCliente');
        });

        DB::table('serviciocliente')->insert([
            'idservicioCliente' => 100,
            'cliente_idcliente' => 'CLIENTE-1',
            'almacen_idalmacen' => 60,
        ]);
        DB::table('credenciales')->insert([
            'idcredenciales' => 1,
            'cliente_idcliente' => 'CLIENTE-1',
            'servicioCliente_idservicioCliente' => 100,
        ]);

        try {
            $method = new \ReflectionMethod(TicketsService::class, 'credentialAlreadySavedForPlan');
            $method->setAccessible(true);
            $service = new TicketsService();

            $this->assertTrue($method->invoke($service, 'CLIENTE-1', 60));
            $this->assertFalse($method->invoke($service, 'CLIENTE-1', 61));
            $this->assertFalse($method->invoke($service, 'CLIENTE-2', 60));
        } finally {
            Schema::dropIfExists('credenciales');
            Schema::dropIfExists('serviciocliente');
        }
    }

    public function test_persist_temp_session_stores_new_client_choice_and_clears_credentials_for_existing_client(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
            $table->unsignedBigInteger('tipoOperacion_idtipoOperacion')->default(0);
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode(['credenciales' => ['10' => ['usuario' => 'anterior', 'clave' => 'anterior']]]),
        ]);

        try {
            $service = new TicketsService();
            $newClientData = $service->persistTempSession(
                Request::create('/', 'POST', ['cliente_nuevo' => '1']),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );
            $existingClientData = $service->persistTempSession(
                Request::create('/', 'POST', ['cliente_nuevo' => '0']),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertTrue($newClientData['cliente_nuevo']);
            $this->assertFalse($existingClientData['cliente_nuevo']);
            $this->assertSame([], $existingClientData['credenciales']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_persist_temp_session_keeps_each_view_comment_separate(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->unsignedBigInteger('tipoOperacion_idtipoOperacion')->nullable();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert(['idticket' => 1, 'temp_data' => '{}']);

        try {
            $service = new TicketsService();
            $commentsByView = [
                3 => 'Observación de Vista 3',
                4 => 'Comentario de Vista 4',
                2 => 'Comentario de la vista 2',
                5 => 'Comentario de la vista 5',
                6 => 'Comentario de la vista 6',
            ];
            foreach ($commentsByView as $vistaId => $comment) {
                $request = Request::create('/', 'POST', ['comentario' => $comment]);
                $savedData = $service->persistTempSession(
                    $request,
                    $vistaId,
                    'ticket_temp_1',
                    1,
                    'operador'
                );
            }

            $this->assertSame('Comentario de la vista 2', $savedData['comentario']);
            $this->assertSame([
                1 => 'Comentario de la vista 2',
                2 => 'Comentario de la vista 5',
                3 => 'Comentario de la vista 6',
            ], $savedData['comentarios']);
            $this->assertSame('Observación de Vista 3', $savedData['comentario_vista3']);
            $this->assertSame('Comentario de Vista 4', $savedData['comentario_vista4']);
            $this->assertSame('Comentario de la vista 5', $savedData['comentario_vista5']);

            $vista4ReturnData = $service->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'back_to_2',
                    'comentario_devolucion' => 'Motivo desde Vista 4',
                ]),
                4,
                'ticket_temp_1',
                1,
                'operador'
            );
            $this->assertSame('Motivo desde Vista 4', $vista4ReturnData['comentario_devolucion_vista4']);

            $vista3ReturnData = $service->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'back_to_2',
                    'comentario_devolucion' => 'Motivo desde Vista 3',
                ]),
                3,
                'ticket_temp_1',
                1,
                'operador'
            );
            $this->assertSame('Motivo desde Vista 3', $vista3ReturnData['comentario_devolucion_vista3']);
            $this->assertSame('Motivo desde Vista 4', $vista3ReturnData['comentario_devolucion_vista4']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_persist_temp_session_updates_return_observation_without_replacing_view_comment(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'comentario_vista1' => 'Comentario propio de Vista 1',
                'comentario_vista3' => 'Observación original',
                'comentario_devolucion' => 'Observación original',
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'comentario' => 'Comentario propio actualizado',
                    'comentario_devolucion' => 'Observación editada en Vista 1',
                ]),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame('Comentario propio actualizado', $savedData['comentario_vista1']);
            $this->assertSame('Observación original', $savedData['comentario_vista3']);
            $this->assertSame('Observación editada en Vista 1', $savedData['comentario_devolucion']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_vista_one_persists_operators_and_clears_previous_phone_numbers(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'numeros' => ['10' => ['999111222']],
                'planes' => ['10' => [0 => ['20_1']]],
                'comentario' => 'Comentario previo de Vista 2',
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'operadores' => ['10' => ['7']],
                    'comentario' => ' Observación de Vista 1 ',
                    'referencia_cliente' => [
                        'fecha_inicio' => '2026-12-03T08:30',
                        'fecha_fin' => '2026-12-03T10:30',
                        'ubicacion' => 'Av. Lima 123',
                        'latitud' => '-12.0464',
                        'longitud' => '-77.0428',
                    ],
                ]),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame(['10' => ['7']], $savedData['operadores']);
            $this->assertSame([], $savedData['numeros']);
            $this->assertSame(['10' => [0 => ['20_1']]], $savedData['planes']);
            $this->assertSame('Observación de Vista 1', $savedData['comentario_vista1']);
            $this->assertSame('Comentario previo de Vista 2', $savedData['comentario']);
            $this->assertSame([
                'fecha_inicio' => '2026-12-03T08:30',
                'fecha_fin' => '2026-12-03T10:30',
                'ubicacion' => 'Av. Lima 123',
                'latitud' => '-12.0464',
                'longitud' => '-77.0428',
            ], $savedData['referencia_cliente']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_vista_one_keeps_phone_numbers_for_unchanged_operators(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'operadores' => ['10' => ['7', '8']],
                'numeros' => ['10' => ['555111111', '555222222']],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'operadores' => ['10' => ['7', '9']],
                ]),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame(['10' => ['555111111']], $savedData['numeros']);
            $this->assertSame(['10' => ['7', '9']], $savedData['operadores']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_partial_save_preserves_existing_unit_assignments_and_adds_missing_values(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'persisted_units' => ['10:0' => '2026-12-04 10:00:00'],
                'imeis' => ['10' => [0 => 'IMEI-GUARDADO', 1 => '']],
                'placas' => ['10' => [0 => 'ABC-123', 1 => '']],
                'numeros' => ['10' => [0 => '999111222', 1 => '']],
                'operadores' => ['10' => [0 => '1', 1 => '']],
                'row_completion' => [2 => ['10:0']],
                'row_completion_saved' => [2 => true],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'partial_save',
                    'row_completion_present' => '1',
                    'row_completion' => [2 => ['10:0', '10:1']],
                    'imeis' => ['10' => [0 => 'IMEI-ALTERADO', 1 => 'IMEI-NUEVO']],
                    'placas' => ['10' => [0 => 'XYZ-999', 1 => 'DEF-456']],
                    'numeros' => ['10' => [0 => '999000000', 1 => '988111222']],
                    'operadores' => ['10' => [0 => '2', 1 => '2']],
                ]),
                2,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame('IMEI-GUARDADO', $savedData['imeis']['10'][0]);
            $this->assertSame('ABC-123', $savedData['placas']['10'][0]);
            $this->assertSame('999111222', $savedData['numeros']['10'][0]);
            $this->assertSame('IMEI-NUEVO', $savedData['imeis']['10'][1]);
            $this->assertSame('', $savedData['placas']['10'][1]);
            $this->assertSame('988111222', $savedData['numeros']['10'][1]);
            $this->assertSame(['10:0', '10:1'], $savedData['row_completion'][2]);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_returned_persisted_unit_can_be_corrected_in_vista_two(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
            $table->unsignedBigInteger('tipoOperacion_idtipoOperacion')->default(0);
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'persisted_units' => ['10:0' => '2026-12-18 10:00:00'],
                'imeis' => ['10' => [0 => 'IMEI-123']],
                'returned_equipment_units' => [
                    '10:0' => [
                        'status' => 'returned',
                        'comment' => 'IMEI incorrecto',
                    ],
                ],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'partial_save',
                    'imeis' => ['10' => [0 => 'IMEI-963']],
                ]),
                2,
                'ticket_temp_1',
                1,
                'despacho',
                ['imeis']
            );

            $this->assertSame('IMEI-963', $savedData['imeis']['10'][0]);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_vista_two_reentry_leaves_later_view_selections_pending_for_reconfirmation(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
            $table->unsignedBigInteger('tipoOperacion_idtipoOperacion')->default(0);
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'returned_equipment_units' => [
                    '100:4' => ['status' => 'returned'],
                ],
                'row_completion' => [
                    2 => ['100:0', '100:1', '100:2', '100:3'],
                    3 => ['100:0', '100:1', '100:2', '100:3'],
                    4 => ['100:0', '100:1', '100:2', '100:3'],
                    5 => ['100:0', '100:1', '100:2', '100:3'],
                    6 => ['100:0', '100:1', '100:2', '100:3'],
                ],
                'row_completion_saved' => [2 => true, 3 => true, 4 => true, 5 => true, 6 => true],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'partial_save',
                    'row_completion_present' => '1',
                    'row_completion' => [2 => ['100:0', '100:1', '100:2', '100:3', '100:4']],
                ]),
                2,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame('reingresado', $savedData['returned_equipment_units']['100:4']['status']);
            foreach ([3, 4, 5, 6] as $vistaId) {
                $this->assertSame(['100:0', '100:1', '100:2', '100:3'], $savedData['row_completion'][$vistaId]);
            }
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_edit_save_replaces_the_saved_row_selection_when_a_row_is_unchecked(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->unsignedBigInteger('tipoOperacion_idtipoOperacion')->default(0);
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'row_completion' => [5 => ['10:0', '10:1']],
                'row_completion_saved' => [5 => true],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'edit_save',
                    'row_completion_present' => '1',
                    'row_completion' => [5 => ['10:1']],
                    'row_completion_pending' => [5 => ['10:0']],
                ]),
                5,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame(['10:1'], $savedData['row_completion'][5]);
            $this->assertSame(['10:0'], $savedData['row_completion_pending'][5]);
            $this->assertTrue($savedData['row_completion_saved'][5]);
            $this->assertSame('operador', $savedData['row_completion_users'][5]);

            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'edit_save',
                    'row_completion_present' => '1',
                    'row_completion_pending' => [5 => []],
                ]),
                5,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame([], $savedData['row_completion'][5]);
            $this->assertSame([], $savedData['row_completion_pending'][5]);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_partial_save_corrects_existing_unpersisted_values_but_keeps_persisted_units_locked(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
            $table->unsignedBigInteger('tipoOperacion_idtipoOperacion')->default(0);
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'persisted_units' => ['10:1' => '2026-12-04 10:00:00'],
                'imeis' => ['10' => [0 => 'IMEI-INCORRECTO', 1 => 'IMEI-REGISTRADO']],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'partial_save',
                    'imeis' => ['10' => [0 => 'IMEI-CORRECTO', 1 => 'IMEI-NO-PERMITIDO']],
                ]),
                3,
                'ticket_temp_1',
                1,
                'operador',
                ['imeis']
            );

            $this->assertSame('IMEI-CORRECTO', $savedData['imeis']['10'][0]);
            $this->assertSame('IMEI-REGISTRADO', $savedData['imeis']['10'][1]);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_partial_save_adds_missing_credentials_and_only_edits_existing_credentials_in_window(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'credenciales' => [
                    '201' => ['usuario' => 'usuario-anterior', 'clave' => 'clave-anterior'],
                ],
            ]),
        ]);

        try {
            $request = Request::create('/', 'POST', [
                'action' => 'partial_save',
                'credenciales' => [
                    '201' => ['usuario' => 'usuario-cambiado', 'clave' => 'clave-cambiada'],
                    '202' => ['usuario' => 'usuario-nuevo', 'clave' => 'clave-nueva'],
                ],
            ]);
            $savedData = (new TicketsService())->persistTempSession(
                $request,
                5,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame('usuario-anterior', $savedData['credenciales']['201']['usuario']);
            $this->assertSame('usuario-nuevo', $savedData['credenciales']['202']['usuario']);

            $savedData = (new TicketsService())->persistTempSession(
                $request,
                5,
                'ticket_temp_1',
                1,
                'operador',
                ['credenciales']
            );

            $this->assertSame('usuario-cambiado', $savedData['credenciales']['201']['usuario']);
            $this->assertSame('clave-cambiada', $savedData['credenciales']['201']['clave']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_returned_vista_two_unit_can_replace_saved_assignments_when_resubmitted(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'persisted_units' => ['10:0' => '2026-12-04 10:00:00'],
                'imeis' => ['10' => [0 => 'IMEI-BLOQUEADO', 1 => 'IMEI-INCORRECTO']],
                'numeros' => ['10' => [0 => '999111111', 1 => '999222222']],
                'operadores' => ['10' => [0 => '1', 1 => '1']],
                'row_completion' => [2 => ['10:0']],
                'row_completion_saved' => [2 => true],
                'returned_equipment_units' => [
                    '10:1' => [
                        'status' => 'returned',
                        'comment' => 'IMEI incorrecto',
                    ],
                ],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'save_progress',
                    'row_completion_present' => '1',
                    'row_completion' => [2 => ['10:0', '10:1']],
                    'imeis' => ['10' => [0 => 'IMEI-NO-CAMBIAR', 1 => 'IMEI-CORRECTO']],
                    'numeros' => ['10' => [0 => '999000000', 1 => '999333333']],
                    'operadores' => ['10' => [0 => '2', 1 => '1']],
                ]),
                2,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame('IMEI-BLOQUEADO', $savedData['imeis']['10'][0]);
            $this->assertSame('IMEI-CORRECTO', $savedData['imeis']['10'][1]);
            $this->assertSame('999333333', $savedData['numeros']['10'][1]);
            $this->assertSame('reingresado', $savedData['returned_equipment_units']['10:1']['status']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_vista_four_return_reason_does_not_replace_its_regular_comment(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'comentario_vista4' => 'Recepción conforme con las filas aprobadas.',
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'back_to_2',
                    'comentario' => 'Corregir IMEI de la fila 2.',
                    'comentario_devolucion' => 'Corregir IMEI de la fila 2.',
                ]),
                4,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame('Recepción conforme con las filas aprobadas.', $savedData['comentario_vista4']);
            $this->assertSame('Corregir IMEI de la fila 2.', $savedData['comentario_devolucion']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_partial_save_persists_vista_one_comment_and_reference_without_changing_saved_units(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'persisted_units' => ['10:0' => '2026-12-04 10:00:00'],
                'placas' => ['10' => [0 => 'ABC-123', 1 => '']],
                'operadores' => ['10' => [0 => '1', 1 => '']],
                'comentario_vista1' => 'Comentario anterior',
                'referencia_cliente' => [
                    'fecha_inicio' => '2026-12-08T08:00',
                    'fecha_fin' => '2026-12-08T23:59',
                    'ubicacion' => 'Ubicación anterior',
                    'latitud' => '-12.0464',
                    'longitud' => '-77.0428',
                ],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'partial_save',
                    'placas' => ['10' => [0 => 'XYZ-999', 1 => 'DEF-456']],
                    'operadores' => ['10' => [0 => '2', 1 => '2']],
                    'comentario' => 'Comentario nuevo',
                    'referencia_cliente' => [
                        'fecha_inicio' => '2026-12-09T08:00',
                        'fecha_fin' => '2026-12-09T23:59',
                        'ubicacion' => 'Ubicación nueva',
                        'latitud' => '-12.0500',
                        'longitud' => '-77.0500',
                    ],
                ]),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame('ABC-123', $savedData['placas']['10'][0]);
            $this->assertSame('DEF-456', $savedData['placas']['10'][1]);
            $this->assertSame('Comentario nuevo', $savedData['comentario_vista1']);
            $this->assertSame('Ubicación nueva', $savedData['referencia_cliente']['ubicacion']);
            $this->assertSame('-12.0500', $savedData['referencia_cliente']['latitud']);
            $this->assertSame('-77.0500', $savedData['referencia_cliente']['longitud']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_vista_two_partial_save_cannot_change_vehicle_assignment(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode(['placas' => ['10' => [0 => 'ABC-123']]]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'partial_save',
                    'placas' => ['10' => [0 => 'XYZ-999']],
                    'imeis' => ['10' => [0 => 'IMEI-NEW']],
                ]),
                2,
                'ticket_temp_1',
                1,
                'operador',
                ['placas', 'imeis']
            );

            $this->assertSame('ABC-123', $savedData['placas']['10'][0]);
            $this->assertSame('IMEI-NEW', $savedData['imeis']['10'][0]);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_partial_row_progress_persists_comments_for_all_row_selection_views(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert(['idticket' => 1]);

        try {
            $commentLocations = [
                1 => ['comentario_vista1', null],
                2 => ['comentarios', 1],
                3 => ['comentario_vista3', null],
                4 => ['comentario_vista4', null],
                5 => ['comentarios', 2],
                6 => ['comentarios', 3],
            ];

            foreach ($commentLocations as $vistaId => [$field, $index]) {
                DB::table('ticket')->where('idticket', 1)->update(['temp_data' => null]);
                $comment = 'Comentario de Vista ' . $vistaId;
                $savedData = (new TicketsService())->persistTempSession(
                    Request::create('/', 'POST', [
                        'action' => $vistaId === 6 ? 'complete' : 'save_progress',
                        'row_completion_present' => '1',
                        'row_completion' => [$vistaId => ['10:0']],
                        'comentario' => $comment,
                    ]),
                    $vistaId,
                    'ticket_temp_1',
                    1,
                    'operador'
                );

                $storedComment = $index === null
                    ? $savedData[$field]
                    : $savedData[$field][$index];
                $this->assertSame($comment, $storedComment);
                $this->assertSame(['10:0'], $savedData['row_completion'][$vistaId]);
                if ($vistaId === 2) {
                    $this->assertSame(
                        [['name' => 'Despacho de mercadería', 'comment' => $comment]],
                        (new TicketsService())->previousViewComments($savedData, [
                            (object) [
                                'vista_idvista' => 2,
                                'vista_nombre' => 'Despacho de mercadería',
                            ],
                        ])
                    );
                }
            }
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_temp_resources_are_reserved_by_other_open_tickets_only(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->string('estado');
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            [
                'idticket' => 1,
                'estado' => 'Activo',
                'temp_data' => json_encode(['imeis' => ['SELF-IMEI'], 'numeros' => ['SELF-NUMBER']]),
            ],
            [
                'idticket' => 2,
                'estado' => 'En proceso',
                'temp_data' => json_encode([
                    'imeis' => ['  imei-open  '],
                    'component_imeis' => ['sensor-1' => [0 => 'component-open']],
                    'numeros' => ['number-open'],
                ]),
            ],
            [
                'idticket' => 3,
                'estado' => 'Resuelto',
                'temp_data' => json_encode(['imeis' => ['IMEI-CLOSED'], 'numeros' => ['NUMBER-CLOSED']]),
            ],
            [
                'idticket' => 4,
                'estado' => 'Anulado',
                'temp_data' => json_encode(['imeis' => ['IMEI-ANNULLED'], 'numeros' => ['NUMBER-ANNULLED']]),
            ],
        ]);

        try {
            $service = new TicketsService();
            $method = new \ReflectionMethod($service, 'getReservedTempResources');
            $reserved = $method->invoke($service, 1);

            $this->assertSame([
                'IMEI-OPEN' => true,
                'COMPONENT-OPEN' => true,
            ], $reserved['imeis']);
            $this->assertSame(['NUMBER-OPEN' => true], $reserved['numbers']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }
}
