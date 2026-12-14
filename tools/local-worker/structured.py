"""One AI research/adaptation call. PHP owns source mapping, assembly and local previews."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess


class StructuredError(ValueError):
    pass


def environment():
    return {key: value for key, value in os.environ.items() if key not in ('OPENAI_API_KEY', 'CODEX_API_KEY')}


def compile_local(folder, action):
    php = os.environ.get('WORKLOOK_PHP_BINARY') or shutil.which('php')
    if not php or not Path(php).is_file():
        raise StructuredError('PHP CLI was not found. Install the project dependencies before local preparation/assembly.')
    script = Path(__file__).with_name('assemble.php')
    result = subprocess.run([php, '-d', 'display_errors=0', '-d', 'log_errors=0', str(script), action, str(folder)],
                            capture_output=True, env=environment())
    if result.returncode:
        raise StructuredError('Local validation/assembly failed. Source, AI output and existing reviewed results were preserved. No upload or email.')
    return json.loads(result.stdout)


def prepare(folder):
    return compile_local(folder, 'prepare')


def assemble(folder):
    return compile_local(folder, 'assemble')


def run(codex, folder, save_json, validate_shape):
    prepare(folder)
    paths = [folder / name for name in ('ai-input.json', 'ai-result.schema.json', 'AI-TASK.md')]
    fingerprint = hashlib.sha256(b''.join(path.read_bytes() for path in paths)).hexdigest()
    receipt_path = folder / 'structured-state.json'
    receipt = json.loads(receipt_path.read_text(encoding='utf-8')) if receipt_path.exists() else {}
    target = folder / 'ai-result.json'
    if target.exists() and receipt.get('input') == fingerprint and receipt.get('output') == hashlib.sha256(target.read_bytes()).hexdigest():
        assemble(folder)
        return
    if target.exists():
        raise StructuredError('Existing AI draft preserved. Run assemble or archive the draft before a new model call.')
    temporary = folder / 'ai-result.running.json'
    command = [codex, '-c', 'forced_login_method="chatgpt"', '-c', 'web_search="live"', 'exec', '--ephemeral',
               '--sandbox', 'workspace-write', '--skip-git-repo-check', '-C', str(folder),
               '--output-schema', str(folder / 'ai-result.schema.json'), '--output-last-message', str(temporary), '-']
    with (folder / 'ai-result.log.txt').open('w', encoding='utf-8') as log:
        result = subprocess.run(command, input=(folder / 'AI-TASK.md').read_text(encoding='utf-8'), text=True,
                                encoding='utf-8', stdout=log, stderr=log, env=environment())
    try:
        if result.returncode or not temporary.is_file() or temporary.stat().st_size > 500000:
            raise StructuredError('Codex stopped (limit, login or tool error). Completed local files were preserved.')
        output = json.loads(temporary.read_text(encoding='utf-8-sig'))
        schema = json.loads((folder / 'ai-result.schema.json').read_text(encoding='utf-8'))
        validate_shape(schema, output)
        if target.exists():
            os.replace(target, folder / ('ai-result.previous-' + os.urandom(4).hex() + '.json'))
        os.replace(temporary, target)
        # A rendering/validation failure must never spend another model call for the same saved response.
        save_json(receipt_path, {'input': fingerprint, 'output': hashlib.sha256(target.read_bytes()).hexdigest()})
        assemble(folder)
    except (ValueError, OSError):
        if temporary.exists():
            os.replace(temporary, folder / 'ai-result.incomplete.json')
        raise StructuredError('AI output failed validation or assembly. Private drafts were preserved; nothing published.') from None
