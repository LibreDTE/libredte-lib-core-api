<?php

declare(strict_types=1);

/**
 * LibreDTE: Core - El núcleo de LibreDTE Edición Comunidad en una API
 * Copyright (C) LibreDTE <https://www.libredte.cl>
 *
 * Este programa es software libre: usted puede redistribuirlo y/o modificarlo
 * bajo los términos de la Licencia Pública General Affero de GNU publicada por
 * la Fundación para el Software Libre, ya sea la versión 3 de la Licencia, o
 * (a su elección) cualquier versión posterior de la misma.
 *
 * Este programa se distribuye con la esperanza de que sea útil, pero SIN
 * GARANTÍA ALGUNA; ni siquiera la garantía implícita MERCANTIL o de APTITUD
 * PARA UN PROPÓSITO DETERMINADO. Consulte los detalles de la Licencia Pública
 * General Affero de GNU para obtener una información más detallada.
 *
 * Debería haber recibido una copia de la Licencia Pública General Affero de
 * GNU junto a este programa.
 *
 * En caso contrario, consulte <http://www.gnu.org/licenses/agpl.html>.
 */

namespace App\Tests;

use App\Application;
use App\Controller\ApiController;
use Derafu\Kernel\Environment;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Prueba la aplicación real con su configuración real: el contenedor compila,
 * el enrutamiento llega al controlador y el controlador despacha operaciones
 * de lib-core, sin servidor web ni Docker.
 */
#[CoversClass(Application::class)]
#[CoversClass(ApiController::class)]
final class ApplicationTest extends TestCase
{
    private string $sessionPath;

    private string $previousSessionPath;

    protected function setUp(): void
    {
        // El manejador de peticiones usa sesión: se guarda en un directorio
        // temporal para no depender del sistema donde corren los tests.
        $this->sessionPath = sys_get_temp_dir() . '/libredte-lib-core-api-' . bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($this->sessionPath);
        $previous = session_save_path();
        $this->previousSessionPath = $previous === false ? '' : $previous;
        session_save_path($this->sessionPath);
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_save_path($this->previousSessionPath);
        (new Filesystem())->remove($this->sessionPath);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheApiPublishesAnOpenApiDocumentWithAllTheOperationsDocumented(): void
    {
        $response = $this->send('GET', '/api/openapi-docs.json');

        $this->assertSame(200, $response->getStatusCode());
        $document = $this->decode($response);
        $this->assertSame('3.1.0', $document['openapi'] ?? null);
        $paths = $document['paths'] ?? null;
        $this->assertIsArray($paths);
        $this->assertNotEmpty($paths);
        foreach ($paths as $path => $methods) {
            $this->assertIsArray($methods);
            foreach ($methods as $method => $operation) {
                $this->assertIsArray($operation);
                $this->assertNotEmpty($operation['summary'] ?? null, sprintf('%s %s has no summary.', $method, $path));
                $this->assertNotEmpty($operation['description'] ?? null, sprintf('%s %s has no description.', $method, $path));
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheApiListsThePackagesOfTheCore(): void
    {
        $response = $this->send('GET', '/api/index');

        $this->assertSame(200, $response->getStatusCode());
        $packages = $this->decode($response)['packages'] ?? null;
        $this->assertIsArray($packages);
        $ids = array_column($packages, 'id');
        $this->assertContains('billing', $ids);
        $this->assertContains('system', $ids);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheApiDispatchesARealOperationOfTheCore(): void
    {
        $response = $this->send('POST', '/api/billing/identifier/caf_faker/create', [
            'parameters' => [
                'emisor' => ['rut' => '76192083-9', 'razon_social' => 'SASCO SpA'],
                'codigoDocumento' => 33,
                'folioDesde' => 1,
                'folioHasta' => 100,
            ],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $data = $this->decode($response)['data'] ?? null;
        $this->assertIsArray($data);
        $this->assertSame('CAF33D1H100', $data['id'] ?? null);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheApiAnswersAnErrorWhenAnOperationLacksARequiredParameter(): void
    {
        $response = $this->send('POST', '/api/billing/identifier/caf_faker/create', [
            'parameters' => [],
        ]);

        $this->assertSame(422, $response->getStatusCode());
        $problem = $this->decode($response);
        $this->assertSame(
            'Derafu\BackboneDispatcher\Exception\MissingParameterException',
            $problem['title'] ?? null
        );
    }

    /**
     * Envía una petición a la aplicación real.
     *
     * @param array<array-key, mixed>|null $body
     */
    private function send(string $method, string $path, ?array $body = null): ResponseInterface
    {
        $application = new Application(new Environment('test', true, [
            'PROJECT_DIR' => dirname(__DIR__, 2),
            'APP_URL' => 'http://localhost',
        ]));

        $request = new ServerRequest(
            $method,
            'http://localhost' . $path,
            $body === null ? [] : ['Content-Type' => 'application/json'],
            $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR),
            '1.1',
            ['REMOTE_ADDR' => '127.0.0.1']
        );

        // El manejador emite cabeceras de sesión: se contiene la salida para
        // que no ensucie el resultado de los tests.
        ob_start();
        try {
            return $application->handle($request);
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
