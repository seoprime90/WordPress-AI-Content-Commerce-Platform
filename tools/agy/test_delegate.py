#!/usr/bin/env python3
"""Offline checks of what may be sent to agy and how its answer is judged. Needs git, not agy."""
import subprocess
import tempfile
import unittest
from pathlib import Path

import delegate

ASSIGN = ["-c", "user.name=t", "-c", "user.email=t@example.test"]


class ExportTest(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.repo, self.target = Path(temporary.name) / "repo", Path(temporary.name) / "out"
        self.repo.mkdir()
        original, delegate.REPO = delegate.REPO, self.repo
        self.addCleanup(setattr, delegate, "REPO", original)

    def commit(self, name, content):
        (self.repo / name).write_text(content)
        for args in (["init", "-q"], ["add", name], [*ASSIGN, "commit", "-qm", "x"]):
            subprocess.run(["git", "-C", str(self.repo), *args], check=True)

    def test_only_committed_content_is_exported(self):
        self.commit("a.txt", "committed")
        (self.repo / "a.txt").write_text("edited")
        (self.repo / "untracked.txt").write_text("private")
        self.assertEqual(["a.txt"], delegate.export_files("HEAD", ["."], self.target))
        self.assertEqual("committed", (self.target / "a.txt").read_text())

    def test_symlinks_are_skipped(self):
        self.commit("a.txt", "x")
        (self.repo / "link").symlink_to("/etc/passwd")
        self.commit("link2", "y")
        subprocess.run(["git", "-C", str(self.repo), "add", "link"], check=True)
        subprocess.run(["git", "-C", str(self.repo), *ASSIGN, "commit", "-qm", "l"], check=True)
        self.assertNotIn("link", delegate.export_files("HEAD", ["."], self.target))

    def test_secret_looking_names_and_contents_are_refused(self):
        self.commit("server.pem", "x")
        with self.assertRaises(delegate.Refused):
            delegate.export_files("HEAD", ["server.pem"], self.target)
        self.commit("notes.md", "-----BEGIN RSA " + "PRIVATE KEY-----")
        with self.assertRaises(delegate.Refused):
            delegate.export_files("HEAD", ["notes.md"], self.target)

    def test_more_secret_formats_are_refused(self):
        for name, content in ((".netrc", "x"), ("wp-config.php", "x"), (".ssh-config", "-----BEGIN PGP " + "PRIVATE KEY BLOCK-----"),
                              ("a.md", "AKIA" + "A" * 16), ("b.md", "github_pat_" + "a" * 40)):
            self.commit(name, content)
            with self.assertRaises(delegate.Refused, msg=name):
                delegate.export_files("HEAD", [name], self.target)

    def test_a_ref_cannot_be_an_option(self):
        self.commit("a.txt", "x")
        self.assertEqual(40, len(delegate.resolve("HEAD")))
        for ref in ("--output=/tmp/x", "-h", "nope"):
            with self.assertRaises(delegate.Refused, msg=ref):
                delegate.resolve(ref)

    def test_no_match_is_refused(self):
        self.commit("a.txt", "x")
        with self.assertRaises(delegate.Refused):
            delegate.export_files("HEAD", ["missing"], self.target)


class VerdictTest(unittest.TestCase):
    def verdict(self, tools, status="SUCCESS", code=0, state="ACTIVE", answer={"summary": "s"}, unreadable=0):
        events = [{"step_update": {"step_type": "tool", "state": state, "tool_name": t}} for t in tools]
        events.append({"event": "result", "result": {"status": status, "structured_output": answer}})
        return delegate.judge(events, code, unreadable)[0]

    def test_a_tool_is_noticed_in_any_state(self):
        for state in ("DONE", "ERROR"):
            self.assertEqual("failed", self.verdict(["read_url_content"], state=state), state)

    def test_an_unreadable_event_or_missing_answer_fails_the_task(self):
        self.assertEqual("failed", self.verdict([], unreadable=1))
        self.assertEqual("failed", self.verdict([], answer=None))

    def test_task_ids_cannot_leave_the_state_folder(self):
        for task_id in ("../x", "/etc", "", ".."):
            with self.assertRaises(delegate.Refused, msg=task_id):
                delegate.check_id(task_id)

    def test_reads_and_sandbox_stopped_attempts_succeed(self):
        self.assertEqual("succeeded", self.verdict(["read_file", "run_command", "write_file"]))

    def test_tools_that_run_inside_agy_fail_the_task(self):
        for tool in ("read_url_content", "call_mcp_tool", "browser_input", "some_new_tool"):
            self.assertEqual("failed", self.verdict(["read_file", tool]), tool)

    def test_errors_fail_the_task(self):
        self.assertEqual("failed", self.verdict([], status="ERROR"))
        self.assertEqual("failed", self.verdict([], code=1))


if __name__ == "__main__":
    unittest.main()
