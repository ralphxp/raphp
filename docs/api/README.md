# API reference

Generated from the code by `tools/apiref/generate.php` (`make api`); do not edit by hand. It lists every public class, interface and enum of `php/src`, except those in an `Internal` namespace or marked `@internal`, which may change without notice. For how the pieces fit together, read the guides in [`../guide/`](../guide/).

| Namespace | Types |
|---|---|
| [`Raphp\Async`](Async.md) | `BackgroundTasks`, `Cancellation`, `CancelledException`, `CompositeCancellation`, `CompositeException`, `CompositeLengthException`, `DeferredCancellation`, `DeferredFuture`, `Future`, `NullCancellation`, `SignalCancellation`, `SignalException`, `TimeoutCancellation`, `TimeoutException`, `UnhandledFutureError` |
| [`Raphp\Auth`](Auth.md) | `ApiTokens`, `Authenticatable`, `Authenticator`, `LoginResult`, `LoginThrottle`, `PasswordHasher`, `SodiumPasswordHasher`, `TokenUserProvider`, `UserProvider`, `WorkerPasswordHasher` |
| [`Raphp\Core`](Core.md) | `App`, `Kernel` |
| [`Raphp\Core\App`](Core-App.md) | `AppBuilder`, `AppException`, `AppWorker`, `DotEnv`, `Launcher`, `NewProject`, `Settings` |
| [`Raphp\Core\Clock`](Core-Clock.md) | `SystemClock` |
| [`Raphp\Core\Config`](Core-Config.md) | `BuildConfig`, `Config`, `ConfigLoader`, `InvalidConfigException`, `PhpConfig`, `UiConfig`, `WorkerConfig` |
| [`Raphp\Core\Container`](Core-Container.md) | `AutowireDefinition`, `Container`, `ContainerException`, `ContainerFactory`, `Definition`, `FactoryDefinition`, `NotFoundException`, `Reference`, `ValueDefinition` |
| [`Raphp\Core\Logging`](Core-Logging.md) | `LineLogFormatter`, `LogHandler`, `LogLevel`, `LogRecord`, `Logger`, `LoggerFactory`, `MemoryHandler`, `NullHandler`, `StreamHandler` |
| [`Raphp\Crypto`](Crypto.md) | `Crypto`, `CryptoException` |
| [`Raphp\Database`](Database.md) | `Database`, `DatabaseConfig`, `DatabaseException`, `MigrationException`, `Migrations`, `PdoHandlers`, `Queries`, `Transaction` |
| [`Raphp\Dns`](Dns.md) | `ConfigLoader`, `DnsConfig`, `DnsException`, `DnsTimeoutException`, `HostsFile`, `Record`, `RecordType`, `ResolvConfLoader`, `Resolver`, `StaticConfigLoader`, `SystemConfigLoader`, `WindowsConfigLoader` |
| [`Raphp\Error`](Error.md) | `ApplicationException`, `ErrorCode`, `InternalErrorException`, `InvalidParamsException`, `MethodNotFoundException`, `PayloadTooLargeException`, `ProtocolException`, `RaphpException`, `RequestCancelledException`, `RequestTimeoutException`, `RpcException`, `Text`, `WorkerCrashedException`, `WorkerUnavailableException` |
| [`Raphp\Filesystem`](Filesystem.md) | `CooperativeFilesystem`, `CooperativeReadStream`, `FileNotFoundException`, `FileStat`, `FileType`, `Filesystem`, `FilesystemException`, `Path` |
| [`Raphp\Http`](Http.md) | `ClientLimits`, `Cookies`, `Cors`, `CsrfProtection`, `ErrorPages`, `Form`, `FormReader`, `Health`, `HttpClient`, `HttpClientException`, `HttpProcess`, `HttpProcesses`, `HttpServer`, `HttpStatus`, `MasterCalls`, `MemorySessionStorage`, `Metrics`, `RateLimit`, `RateLimitStrategy`, `RequestTracing`, `Router`, `Routes`, `ServerLimits`, `Session`, `SessionException`, `SessionStorage`, `Sessions`, `UploadedFile`, `Uri`, `Url`, `UrlGenerator`, `UrlSigner` |
| [`Raphp\Http\Client`](Http-Client.md) | `ParseException`, `Request`, `Response`, `ResponseBody`, `TimeoutException` |
| [`Raphp\Http\Cookie`](Http-Cookie.md) | `CookieAttributes`, `InvalidCookieException`, `RequestCookie`, `ResponseCookie` |
| [`Raphp\Http\Server`](Http-Server.md) | `Client`, `ClientException`, `ClosureRequestHandler`, `HttpErrorException`, `Message`, `Middleware`, `MissingAttributeError`, `Request`, `RequestBody`, `RequestHandler`, `Response`, `Server`, `Status` |
| [`Raphp\Http\Server\Http2`](Http-Server-Http2.md) | `HpackException` |
| [`Raphp\Ipc`](Ipc.md) | `Protocol` |
| [`Raphp\Ipc\Codec`](Ipc-Codec.md) | `Codec`, `Decoder`, `JsonLineCodec` |
| [`Raphp\Ipc\Message`](Ipc-Message.md) | `Bye`, `Cancel`, `Envelope`, `EnvelopeReader`, `Event`, `Hello`, `Kind`, `Ping`, `Pong`, `Request`, `Response` |
| [`Raphp\Ipc\Transport`](Ipc-Transport.md) | `StreamTransport`, `Transport` |
| [`Raphp\Network`](Network.md) | `Dns`, `Network`, `NetworkException`, `SelfSignedCertificate`, `SocketNetwork`, `Tls` |
| [`Raphp\Process`](Process.md) | `Channel`, `ChannelFactory`, `CommandException`, `CommandOutputLimitException`, `CommandTimeoutException`, `ExitStatus`, `InheritedChannel`, `LoopbackChannel`, `OrphanGuard`, `OutputStream`, `ProcessResult`, `ProcessRunner`, `ProcessSpawner`, `SelfCommand`, `SpawnException`, `WorkerHandle`, `WorkerSpec` |
| [`Raphp\Rpc`](Rpc.md) | `AttributeHandlers`, `Blob`, `HandlerRegistry`, `MethodCatalog`, `MethodDescriptor`, `MiddlewareStack`, `NullProgressReporter`, `ProgressReporter`, `RpcHandler`, `RpcMiddleware`, `RpcPeer`, `RpcPeerOptions`, `RpcRequest`, `RpcResponse` |
| [`Raphp\Rpc\Attribute`](Rpc-Attribute.md) | `Idempotent`, `RpcMethod` |
| [`Raphp\Rpc\Middleware`](Rpc-Middleware.md) | `ErrorMappingMiddleware`, `RetryMiddleware`, `TimingMiddleware`, `TraceIdMiddleware` |
| [`Raphp\Runtime`](Runtime.md) | `Accelerator`, `Accelerators` |
| [`Raphp\Runtime\Libc`](Runtime-Libc.md) | `DescriptorGuard`, `LibcException`, `MemoryFile`, `ParentDeathSignal` |
| [`Raphp\Schedule`](Schedule.md) | `Cron`, `Schedule`, `ScheduledTask`, `Scheduler` |
| [`Raphp\Socket`](Socket.md) | `Certificate`, `ClientTlsContext`, `InheritedListener`, `InternetAddress`, `PendingAcceptError`, `ResourceServerSocket`, `ResourceSocket`, `ResourceUdpSocket`, `ServerSocket`, `ServerTlsContext`, `Socket`, `SocketAddress`, `SocketException`, `TlsException`, `TlsInfo`, `TlsVersion`, `UdpSocket`, `UnixAddress` |
| [`Raphp\Stream`](Stream.md) | `BufferException`, `ClosedException`, `CompressingStream`, `CompressionException`, `CompressionFormat`, `DecompressingStream`, `LineBuffer`, `LineReader`, `LineTooLongException`, `PendingReadError`, `ProgressStream`, `ReadableBuffer`, `ReadableIterableStream`, `ReadableResourceStream`, `ReadableStream`, `ReadsInChunks`, `StreamException`, `WritableBuffer`, `WritableResourceStream`, `WritableStream` |
| [`Raphp\Supervisor`](Supervisor.md) | `Lease`, `RecyclePolicy`, `RestartPolicy`, `Routing`, `Supervisor`, `WorkerDefinition`, `WorkerEvent`, `WorkerEventType`, `WorkerState` |
| [`Raphp\Tracing`](Tracing.md) | `Span`, `Trace`, `TraceContext`, `TraceProcessor`, `Tracer` |
| [`Raphp\Ui`](Ui.md) | `Application`, `Window`, `WorkerClient` |
| [`Raphp\Ui\Batch`](Ui-Batch.md) | `CommandBatcher`, `CommandSink`, `InvalidBatchException`, `SentCommand` |
| [`Raphp\Ui\Event`](Ui-Event.md) | `HandlerFailed`, `UiEvent`, `UiEventDispatcher`, `UiHandler`, `UiMiddleware` |
| [`Raphp\Ui\Ffi`](Ui-Ffi.md) | `AbiVersion`, `Frame`, `Library`, `Loader`, `Shim`, `ShimClosedException`, `ShimEvent`, `ShimException`, `ShimLoadException`, `ShimLocator`, `ShimPoisonedException` |
| [`Raphp\Ui\Screen`](Ui-Screen.md) | `InvalidStateException`, `Screen`, `ScreenState` |
| [`Raphp\Ui\Theme`](Ui-Theme.md) | `ColorScheme`, `CurrentTheme`, `Spacing`, `Theme`, `ThemeMode` |
| [`Raphp\Ui\Tree`](Ui-Tree.md) | `TextRevisions`, `VirtualTree`, `WidgetIds`, `WidgetLookup` |
| [`Raphp\Ui\Widget`](Ui-Widget.md) | `Button`, `Canvas`, `Checkbox`, `Column`, `InvalidWidgetException`, `Label`, `ProgressBar`, `Role`, `Row`, `ScrollView`, `TextInput`, `Widget` |
| [`Raphp\Validation`](Validation.md) | `Field`, `ValidationResult`, `Validator` |
| [`Raphp\View`](View.md) | `Html`, `ViewException`, `Views` |
| [`Raphp\WebSocket`](WebSocket.md) | `Broadcaster`, `WebSocketClient`, `WebSocketCloseCode`, `WebSocketCloseInfo`, `WebSocketClosedException`, `WebSocketConnection`, `WebSocketConnector`, `WebSocketEndpoint`, `WebSocketLimits`, `WebSocketMessage` |
| [`Raphp\Worker`](Worker.md) | `WorkerArguments`, `WorkerRuntime` |
