import copy
import datetime
import importlib.util
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('structured_worklook', Path(__file__).with_name('worklook.py'))
w = importlib.util.module_from_spec(spec);spec.loader.exec_module(w)


class StructuredAssemblyTest(unittest.TestCase):
    def setUp(self):
        self.repo = Path(__file__).resolve().parents[2]
        base = self.repo / 'var/local-worker-tests';base.mkdir(parents=True, exist_ok=True)
        self.temporary = tempfile.TemporaryDirectory(dir=base);self.addCleanup(self.temporary.cleanup)
        fixture = json.loads((self.repo / 'tests/Fixtures/structured-work.json').read_text(encoding='utf-8'))
        self.package = fixture['package'];self.result = fixture['result']
        self.result['matches'][0]['checked_at'] = datetime.date.today().isoformat()
        self.folder = Path(self.temporary.name) / self.package['request_id'];self.folder.mkdir()
        w.save_json(self.folder / 'package.json', self.package)

    def test_php_assembly_creates_pdf_page_email_and_ready_json_without_model_or_network(self):
        with patch.object(w.urllib.request, 'build_opener') as network:
            prepared = w.structured.prepare(self.folder)
            inputs = json.loads((self.folder / 'ai-input.json').read_text(encoding='utf-8'))
            self.assertEqual(3, prepared['protocol_version']);self.assertIn('resume_units', inputs)
            self.assertNotIn('resume_text', inputs);self.assertNotIn('instructions', inputs)
            w.save_json(self.folder / 'ai-result.json', self.result)
            assembled = w.structured.assemble(self.folder)
            self.assertFalse(assembled['email_sent']);network.assert_not_called()
        self.assertEqual(self.result, json.loads((self.folder / 'result.json').read_text(encoding='utf-8')))
        pdf = (self.folder / 'preview/cv-1.pdf').read_bytes()
        self.assertTrue(pdf.startswith(b'%PDF-'))
        self.assertIn(b'https://worklook.pl/', pdf)
        html = (self.folder / 'preview/result.html').read_text(encoding='utf-8')
        self.assertIn('cv-1.pdf', html);self.assertIn('Podsumowanie i zmiany w CV', html)
        self.assertNotIn('<form', html);self.assertNotIn('csrf', html)
        email = (self.folder / 'preview/email.html').read_text(encoding='utf-8')
        self.assertIn('Zakon Text', email);self.assertNotIn('Jan Testowy', email)

    def test_compact_input_keeps_selected_routes_private_notes_and_schema(self):
        self.package['input']['selected_sources'] = ['justjoinit', 'robota', 'dou']
        self.package['selected_sources'] = {'robota': {'search_tip': 'Edited'}, 'dou': {'search_tip': None}}
        self.package['knowledge'] = [
            {'site': 'pracuj', 'content': 'excluded'},
            *[{'site': 'dou', 'content': 'shared', 'source_notes': 'metadata'} for _ in range(12)],
            {'site': 'general', 'scope': 'private', 'content': 'x' * 4001},
        ]
        w.save_json(self.folder / 'package.json', self.package)
        w.structured.prepare(self.folder)
        inputs = json.loads((self.folder / 'ai-input.json').read_text(encoding='utf-8'))
        sources = inputs['selected_sources']
        self.assertEqual({'justjoinit', 'robota', 'dou'}, set(sources))
        self.assertIn('/job-offer/', sources['justjoinit']['search_tip'])
        self.assertEqual('Edited', sources['robota']['search_tip'])
        self.assertNotIn('search_tip', sources['dou'])
        self.assertEqual(1, inputs['knowledge_entries_omitted'])
        self.assertTrue(inputs['knowledge'][0]['content_truncated'])
        self.assertEqual('x' * 4000, inputs['knowledge'][0]['content'])
        self.assertEqual([{'site': 'dou', 'content': 'shared'}] * 11, inputs['knowledge'][1:])
        schema = self.repo / 'resources/local-work/result-v3.schema.json'
        self.assertEqual(json.loads(schema.read_text(encoding='utf-8')),
                         json.loads((self.folder / 'ai-result.schema.json').read_text(encoding='utf-8')))

    def test_existing_untracked_draft_prevents_another_model_call(self):
        w.save_json(self.folder / 'ai-result.json', self.result)
        with patch.object(w.structured, 'compile_local', wraps=w.structured.compile_local) as local:
            with self.assertRaisesRegex(w.structured.StructuredError, 'Existing AI draft'):
                w.structured.run('codex-fixture.exe', self.folder, w.save_json, w.pipeline.validate_shape)
            local.assert_called_once_with(self.folder, 'prepare')
        self.assertFalse((self.folder / 'ai-result.log.txt').exists())

    def test_invalid_claim_never_replaces_existing_reviewed_json(self):
        old = {'reviewed': 'keep'};w.save_json(self.folder / 'result.json', old)
        invalid = copy.deepcopy(self.result);invalid['candidate']['name'] = 'Another candidate'
        w.save_json(self.folder / 'ai-result.json', invalid)
        with self.assertRaises(w.structured.StructuredError):w.structured.assemble(self.folder)
        self.assertEqual(old, json.loads((self.folder / 'result.json').read_text()))
        self.assertFalse((self.folder / 'assembly.json').exists())

    def test_single_codex_invocation_assembles_and_retry_uses_receipt(self):
        original_run = subprocess.run;calls = []
        def fake(command, **kwargs):
            if command[0] != 'codex-fixture.exe':return original_run(command, **kwargs)
            calls.append(command)
            self.assertIn('web_search="live"', command);self.assertIn('forced_login_method="chatgpt"', command)
            self.assertNotIn('OPENAI_API_KEY', kwargs['env'])
            w.save_json(Path(command[command.index('--output-last-message') + 1]), self.result)
            return subprocess.CompletedProcess(command, 0)
        with patch.object(w.structured.subprocess, 'run', side_effect=fake):
            w.structured.run('codex-fixture.exe', self.folder, w.save_json, w.pipeline.validate_shape)
            w.structured.run('codex-fixture.exe', self.folder, w.save_json, w.pipeline.validate_shape)
        self.assertEqual(1, len(calls));self.assertTrue((self.folder / 'result.json').exists())

    def test_limit_preserves_partial_json_and_does_not_promote_result(self):
        original_run = subprocess.run
        def limited(command, **kwargs):
            if command[0] != 'codex-fixture.exe':return original_run(command, **kwargs)
            w.save_json(Path(command[command.index('--output-last-message') + 1]), {'partial': True})
            return subprocess.CompletedProcess(command, 1)
        with patch.object(w.structured.subprocess, 'run', side_effect=limited):
            with self.assertRaises(w.structured.StructuredError):
                w.structured.run('codex-fixture.exe', self.folder, w.save_json, w.pipeline.validate_shape)
        self.assertTrue((self.folder / 'ai-result.incomplete.json').exists());self.assertFalse((self.folder / 'result.json').exists())

    def test_render_failure_retries_code_without_spending_another_model_call(self):
        original_run = subprocess.run;calls = []
        def fake(command, **kwargs):
            if command[0] != 'codex-fixture.exe':return original_run(command, **kwargs)
            calls.append(command)
            w.save_json(Path(command[command.index('--output-last-message') + 1]), self.result)
            return subprocess.CompletedProcess(command, 0)
        with patch.object(w.structured.subprocess, 'run', side_effect=fake):
            with patch.object(w.structured, 'assemble', side_effect=w.structured.StructuredError('render failed')):
                with self.assertRaises(w.structured.StructuredError):
                    w.structured.run('codex-fixture.exe', self.folder, w.save_json, w.pipeline.validate_shape)
            self.assertFalse((self.folder / 'result.json').exists())
            w.structured.run('codex-fixture.exe', self.folder, w.save_json, w.pipeline.validate_shape)
        self.assertEqual(1, len(calls));self.assertTrue((self.folder / 'result.json').exists())


if __name__ == '__main__':unittest.main()
