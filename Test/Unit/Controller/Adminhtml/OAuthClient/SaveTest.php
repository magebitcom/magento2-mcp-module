<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Controller\Adminhtml\OAuthClient;

use InvalidArgumentException;
use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Controller\Adminhtml\OAuthClient\Save;
use Magebit\Mcp\Model\Adminhtml\FormDataPersistence;
use Magebit\Mcp\Model\OAuth\AuthorizationOptionsValidator;
use Magebit\Mcp\Model\OAuth\Client;
use Magebit\Mcp\Model\OAuth\ClientCredentialIssuer;
use Magebit\Mcp\Model\OAuth\ClientRepository;
use Magebit\Mcp\Model\TokenRepository;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Redirect;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\TestCase;

class SaveTest extends TestCase
{
    public function testAnEditedClientWithAnInvalidRedirectUriIsNotSaved(): void
    {
        $request = $this->createMock(HttpRequest::class);
        $request->method('getPostValue')->willReturn([
            'name' => 'Client',
            'redirect_uris' => "http://attacker.example/cb",
            'allow_all_tools' => '1',
        ]);
        $request->method('getParam')->willReturnCallback(
            static fn (string $key, mixed $default = null): mixed => $key === 'id' ? '5' : $default
        );
        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects(self::once())->method('addErrorMessage')
            ->with(self::stringContains('Redirect URIs must be'));
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $context->method('getMessageManager')->willReturn($messages);

        $issuer = $this->createMock(ClientCredentialIssuer::class);
        $issuer->method('assertRedirectUrisValid')->willThrowException(
            new InvalidArgumentException('Redirect URIs must be absolute HTTPS URIs (or http://localhost for development).')
        );
        $clients = $this->createMock(ClientRepository::class);
        $clients->method('getById')->willReturn($this->createMock(Client::class));
        $clients->expects(self::never())->method('save');
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->method('has')->willReturn(true);

        $controller = new Save(
            $context,
            $issuer,
            $clients,
            $registry,
            $this->createMock(FormDataPersistence::class),
            $this->createMock(AuthorizationOptionsValidator::class),
            $this->createMock(TokenRepository::class),
            $this->createMock(LoggerInterface::class)
        );
        $controller->execute();
    }
}
