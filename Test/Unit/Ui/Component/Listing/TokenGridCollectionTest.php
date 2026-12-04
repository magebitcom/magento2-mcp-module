<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Ui\Component\Listing;

use Magebit\Mcp\Ui\Component\Listing\TokenGridCollection;
use PHPUnit\Framework\TestCase;

class TokenGridCollectionTest extends TestCase
{
    public function testTheGridNeverSelectsTheTokenHash(): void
    {
        self::assertSame(
            ['id', 'admin_user_id', 'name', 'scopes_json', 'revoked_at'],
            TokenGridCollection::visibleColumns(
                ['id', 'admin_user_id', 'name', 'token_hash', 'scopes_json', 'revoked_at']
            )
        );
    }
}
