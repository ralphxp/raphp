# `Raphp\Rpc\Attribute`

Generated from the code; do not edit by hand ([index](README.md)).

## Idempotent

`final readonly class Raphp\Rpc\Attribute\Idempotent`

Says that calling this `RpcMethod` twice has the same effect as calling it once, so a
failed call may safely be repeated. Only such methods are retried automatically (see
`\Raphp\Rpc\Middleware\RetryMiddleware`); it has no effect without `#[RpcMethod]`.

## RpcMethod

`final readonly class Raphp\Rpc\Attribute\RpcMethod`

Marks a public method as callable over RPC under the given name, for example
`#[RpcMethod('files.scan')]` (FRAMEWORK 6.4). Found by `\Raphp\Rpc\MethodCatalog`.

The method's parameters are filled from the call's `params` by name and type. Three types are
filled by the framework instead: `\Raphp\Rpc\RpcRequest`, `\Raphp\Async\Cancellation` and
`\Raphp\Rpc\ProgressReporter`.

### RpcMethod::__construct()

```php
public function __construct(public string $name)
```
