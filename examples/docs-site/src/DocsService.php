<?php

declare(strict_types=1);

namespace Raphp\Examples\DocsSite;

use Raphp\Error\ApplicationException;
use Raphp\Rpc\Attribute\Idempotent;
use Raphp\Rpc\Attribute\RpcMethod;

/**
 * The worker's methods: the master asks for a page, the search index or the list of pages, and the worker reads and
 * renders the Markdown. Rendered pages are kept until their file changes.
 */
final readonly class DocsService
{
    public const string WORKER = 'docs';

    public const string NOT_FOUND = 'E_APP_NOT_FOUND';

    public function __construct(private DocsLibrary $library, private Layout $layout) {}

    /**
     * A whole page, ready to send.
     *
     * @throws ApplicationException E_APP_NOT_FOUND when the site has no such page
     */
    #[RpcMethod('docs.page'), Idempotent]
    public function page(string $address): string
    {
        try {
            $page = $this->library->page($address);
        } catch (PageNotFoundException $missing) {
            throw new ApplicationException(self::NOT_FOUND, $missing->getMessage());
        }

        return $this->layout->page($address, $page, $this->library->pages());
    }

    /** The search index, as the JSON the page's script reads. */
    #[RpcMethod('docs.index'), Idempotent]
    public function index(): string
    {
        return json_encode($this->library->index(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Every page's address, in site order.
     *
     * @return list<string>
     */
    #[RpcMethod('docs.addresses'), Idempotent]
    public function addresses(): array
    {
        return array_keys($this->library->pages());
    }
}
