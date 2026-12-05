#!/usr/bin/env python3
"""Mutation testing for Raphp: change the code one small piece at a time and check that a test fails.

A mutant that no test notices ("SURVIVED") points at a missing or weak test.

    python3 tools/mutation/mutate.py mutants.json [--tests "php/tests/Rpc php/tests/Ipc"] [-v]

`mutants.json` is a list of entries `[file, old, new, label]` (and optionally a fifth element, the
PHPUnit --filter for that mutant): `file` is relative to php/src (`../../examples/...` for an example), `old` must appear in it, and the
first occurrence is replaced by `new`.

What makes it quick (the old version ran a whole test directory for every mutant):
- each mutant runs only the tests that belong to the file it changes (see FOCUS, or the fifth element);
  if the filter matches no test, it falls back to the directory of that file;
- PHPUnit stops at the first failing test (--stop-on-defect), so a mutant that is caught costs
  seconds, not the whole run;
- the baseline (unmodified code, same tests) must pass first, otherwise every mutant would look killed.

It works on a COPY of php/src, php/tests, docs, examples, bin, project, vendor and the shim's header and test library in a temporary directory, never in
the repository, and removes it when done. Exit code 0 even with survivors: read the list.
"""
import json
import re
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]

# Tests that exercise a source file, when the file's own name is not enough.
# The value is a PHPUnit --filter pattern (a regular expression over class and test names).
FOCUS = {
    'Rpc/RpcPeer.php': 'RpcPeer',
    'Rpc/Internal/Slots.php': 'Slots|RpcPeer',
    'Rpc/Internal/WaitList.php': 'WaitList|Slots|OutboundQueue',
    'Rpc/Internal/OutboundQueue.php': 'OutboundQueue|RpcPeer',
    'Rpc/Internal/MethodInvoker.php': 'AttributeHandlers',
    'Rpc/Internal/ParameterBinding.php': 'AttributeHandlers',
    'Rpc/AttributeHandlers.php': 'AttributeHandlers',
    'Rpc/RpcPeerOptions.php': 'RpcValues|RpcPeer',
    'Rpc/Middleware/RetryMiddleware.php': 'RetryMiddleware',
    'Rpc/Middleware/TimingMiddleware.php': 'MiddlewareTest|RpcPeerTest',
    'Rpc/Middleware/TraceIdMiddleware.php': 'MiddlewareTest|RpcPeerProtocol',
    'Rpc/Middleware/ErrorMappingMiddleware.php': 'MiddlewareTest|RpcPeerTest',
    'Ipc/Codec/JsonLineCodec.php': 'JsonLine|GoldenFiles|EnvelopeReader',
    'Ipc/Codec/JsonLineDecoder.php': 'JsonLine|GoldenFiles',
    'Ipc/Message/Validation.php': 'Messages|EnvelopeReader',
    'Ipc/Transport/StreamTransport.php': 'StreamTransport',
    'Process/WorkerHandle.php': 'ProcessSpawner',
    'Process/OutputCapture.php': 'ProcessSpawner',
    'Process/ProcessSpawner.php': 'ProcessSpawner|ProcessOrphan|ShimWorkerSpawn',
    'Process/OrphanGuard.php': 'WorkerSpec|ProcessOrphan|ProcessSpawner',
    'Process/ChannelFactory.php': 'ChannelFactory|ProcessSpawner|ProcessOrphan',
    'Runtime/Libc/ParentDeathSignal.php': 'ProcessOrphan',
    'Runtime/Libc/DescriptorGuard.php': 'DescriptorGuard|ShimWorkerSpawn',
    'Ui/Ffi/Shim.php': 'ShimTest|ShimWorkerSpawn',
    'Ui/Ffi/Loader.php': 'LoaderTest',
    'Ui/Widget/Internal/Check.php': 'WidgetTest',
    'Ui/Screen/ScreenState.php': 'ScreenStateTest',
    'Ui/Tree/VirtualTree.php': 'VirtualTree|TextRevisionTreeTest|TypedTextTest',
    'Ui/Tree/Internal/Sequence.php': 'SequenceTest|VirtualTree',
    'Ui/Tree/WidgetIds.php': 'VirtualTree',
    'Ui/Batch/CommandBatcher.php': 'CommandBatcherTest|BadIdBatchGolden',
    'Ui/Event/UiEventDispatcher.php': 'UiEventDispatcherTest|DoubleClickGolden|TextCommitTest|TypedTextTest',
    'Ui/Application.php': 'ApplicationTest|ApplicationShutdownTest|TypedTextTest|ApplicationThemeTest',
    'Ui/Tree/TextRevisions.php': 'TextRevisionTreeTest|TextCommitTest|TypedTextTest',
    'Ui/WorkerClient.php': 'WorkerClientTest|TypedTextTest',
    'Ui/Theme/Theme.php': 'ThemeTest|ApplicationThemeTest',
    'Ui/Theme/Spacing.php': 'ThemeTest',
    'Ui/Theme/CurrentTheme.php': 'ApplicationThemeTest',
    'Ui/Ffi/ShimLocator.php': 'ShimLocatorTest',
    'Network/SocketNetwork.php': 'NetworkTest',
    'Runtime/Libc/MemoryFile.php': 'MemoryFileTest|ShimLocatorTest',
    'Ui/Window.php': 'WindowTest|ApplicationTest',
    'Ui/Widget/Button.php': 'WidgetTest|WidgetShimAgreement',
    'Ui/Widget/Canvas.php': 'WidgetTest|WidgetShimAgreement',
    'Ui/Widget/Checkbox.php': 'WidgetTest|WidgetShimAgreement',
    'Ui/Widget/Column.php': 'WidgetTest|WidgetShimAgreement',
    'Ui/Widget/Label.php': 'WidgetTest|WidgetShimAgreement',
    'Ui/Widget/ProgressBar.php': 'WidgetTest|WidgetShimAgreement',
    'Ui/Widget/Row.php': 'WidgetTest|WidgetShimAgreement',
    'Ui/Widget/ScrollView.php': 'WidgetTest|WidgetShimAgreement',
    'Ui/Widget/TextInput.php': 'WidgetTest|WidgetShimAgreement',
    'Ui/Ffi/Library.php': 'ShimTest',
    'Ui/Ffi/Internal/Native.php': 'ShimTest',
    'Ui/Ffi/ShimEvent.php': 'ShimTest',
    'Ui/Ffi/AbiVersion.php': 'AbiVersionTest|LoaderTest',
    'Supervisor/Internal/Member.php': 'SupervisorTest',
    'Supervisor/Supervisor.php': 'SupervisorTest',
    'Supervisor/RestartPolicy.php': 'SupervisorValues|SupervisorTest',
    'Supervisor/RecyclePolicy.php': 'SupervisorValues',
    'Supervisor/WorkerDefinition.php': 'SupervisorValues',
    'Supervisor/Internal/ProcessMemory.php': 'SupervisorValues',
    'Worker/WorkerArguments.php': 'WorkerArguments|WorkerRuntime',
    'Worker/WorkerRuntime.php': 'WorkerRuntime|ProcessOrphan|ProcessSpawner',
    'Process/InheritedChannel.php': 'InheritedChannel|WorkerRuntime',
    'Core/Kernel.php': 'Kernel',
    'Async/BackgroundTasks.php': 'BackgroundTasks',
    'Process/ProcessRunner.php': 'ProcessRunnerTest',
    'Process/Internal/ExecutableFinder.php': 'ProcessRunnerTest',
    'Runtime/Accelerators.php': 'AcceleratorsTest',
    'Runtime/Accelerator.php': 'AcceleratorsTest',
    'Stream/LineBuffer.php': 'LineBufferTest|LineReaderTest',
    'Stream/LineReader.php': 'LineReaderTest',
    'Stream/ProgressStream.php': 'ProgressStreamTest',
    'Filesystem/CooperativeFilesystem.php': 'CooperativeFilesystemTest|TimeSliceTest|BlockingCallDetector',
    'Filesystem/CooperativeReadStream.php': 'CooperativeFilesystemTest|BlockingCallDetector',
    'Filesystem/Internal/TimeSlice.php': 'TimeSliceTest|CooperativeFilesystemTest',
}


def default_filter(file: str) -> str:
    return FOCUS.get(file) or Path(file).stem


def phpunit(work: Path, args: list[str], timeout: int) -> tuple[int, str]:
    try:
        done = subprocess.run(['php', 'vendor/bin/phpunit', '--no-progress', *args], cwd=work, capture_output=True, timeout=timeout)
    except subprocess.TimeoutExpired:
        return 124, 'timeout'
    return done.returncode, (done.stdout + done.stderr).decode('utf-8', 'replace')


def ran_tests(output: str) -> bool:
    """Whether PHPUnit ran at least one test: its summary line ("OK (", "Tests: ") or a failure report is there."""
    return 'OK (' in output or 'Tests: ' in output or 'FAILURES!' in output or 'ERRORS!' in output


def main() -> int:
    arguments = sys.argv[1:]
    verbose = '-v' in arguments
    tests_dirs = 'php/tests'
    if '--tests' in arguments:
        tests_dirs = arguments[arguments.index('--tests') + 1]
    mutants = json.load(open(next(a for a in arguments if a.endswith('.json'))))

    work = Path(tempfile.mkdtemp(prefix='raphp-mutation-'))
    started = time.time()
    try:
        (work / 'php').mkdir()
        shutil.copytree(ROOT / 'php/src', work / 'php/src')
        shutil.copytree(ROOT / 'php/tests', work / 'php/tests')
        # The examples (their code can be mutated too: a file `../../examples/...`) and the docs they read.
        shutil.copytree(ROOT / 'docs', work / 'docs')
        shutil.copytree(ROOT / 'examples', work / 'examples')
        shutil.copytree(ROOT / 'bin', work / 'bin')  # the raphp launcher (P11.1)
        shutil.copytree(ROOT / 'project', work / 'project')  # the project templates (D101)
        # The tools too (their scripts can be mutated: a file `../../tools/...`), without the mutation tool's own work.
        shutil.copytree(ROOT / 'tools', work / 'tools', ignore=shutil.ignore_patterns('__pycache__'))
        shutil.copytree(ROOT / 'vendor', work / 'vendor', symlinks=True)
        # The tests of the PHP binding load the real shim: its header and the test build of the library.
        (work / 'shim/include').mkdir(parents=True)
        shutil.copy(ROOT / 'shim/include/raphp.h', work / 'shim/include/raphp.h')
        library = ROOT / 'shim/target/debug/libraphp.so'
        if library.is_file():
            (work / 'shim/target/debug').mkdir(parents=True)
            shutil.copy(library, work / 'shim/target/debug/libraphp.so')
        # The release build too: the tests of loading a packed shim (P6.5) embed it.
        release = ROOT / 'shim/target/release/libraphp.so'
        if release.is_file():
            (work / 'shim/target/release').mkdir(parents=True)
            shutil.copy(release, work / 'shim/target/release/libraphp.so')
        for name in ('composer.json', 'composer.lock', 'phpunit.xml'):
            shutil.copy(ROOT / name, work / name)
        subprocess.run(['composer', 'dump-autoload', '-q'], cwd=work, capture_output=True)

        code, output = phpunit(work, tests_dirs.split(), 600)
        if code != 0:
            print('The baseline fails without any mutation, so no result would mean anything:\n' + output[-1500:])
            return 1
        print(f'baseline ok ({time.time() - started:.0f}s to copy and run it once)', flush=True)

        killed = survived = missing = invalid = 0
        slowest = []
        for entry in mutants:
            file, old, new, label = entry[:4]
            path = work / 'php/src' / file
            original = path.read_text()
            if original.count(old) < 1:
                print(f'  N/A       {label}  (pattern not found in {file})', flush=True)
                missing += 1
                continue

            # An empty filter means the default too: `--filter=` with nothing after it is a PHPUnit usage error, which
            # exits non-zero and was once counted as a kill (F111).
            pattern = entry[4] if len(entry) > 4 and entry[4] else default_filter(file)
            path.write_text(original.replace(old, new, 1))
            began = time.time()
            try:
                code, output = phpunit(work, ['--stop-on-defect', f'--filter={pattern}'], 60)
                if 'No tests executed' in output or 'No tests found' in output:
                    directory = 'php/tests/' + file.split('/')[0]
                    code, output = phpunit(work, ['--stop-on-defect', directory], 60)
            finally:
                path.write_text(original)

            took = time.time() - began
            slowest.append((took, label))
            # 124: the tests hung; a watchdog's 'probably deadlocked': a test hung and was stopped. Both detect the mutant.
            if code != 0 and code != 124 and 'probably deadlocked' not in output and not ran_tests(output):  # 124: the tests hung, which detects the mutant
                # PHPUnit stopped before running a test (a usage or configuration error): the mutant proves nothing.
                print(f'  INVALID   {label}  (no test ran: {output.strip().splitlines()[-1] if output.strip() else "no output"})', flush=True)
                invalid += 1
            elif code == 0:
                print(f'  SURVIVED  {label}', flush=True)
                survived += 1
            else:
                killed += 1
                if verbose:
                    print(f'  killed    {label}  ({took:.1f}s)', flush=True)

        slowest.sort(reverse=True)
        print(f'\nmutants: {killed + survived + missing + invalid}   killed: {killed}   SURVIVED: {survived}   not applicable: {missing}   '
              f'INVALID: {invalid}   time: {time.time() - started:.0f}s')
        if verbose and slowest:
            print('slowest: ' + ', '.join(f'{t:.1f}s {l}' for t, l in slowest[:3]))
        return 1 if invalid else 0
    finally:
        shutil.rmtree(work, ignore_errors=True)


if __name__ == '__main__':
    sys.exit(main())
