"""Exercise the production release guard with stub docker and curl commands."""
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "deploy/aws/release.sh"
WORKFLOW = ROOT / ".github/workflows/deploy-aws.yml"
DOCKER = """#!/usr/bin/env bash
echo "$*" >> "$CALLS"
case "$*" in
  *' ps -q '*) [ -n "${STOPPED:-}" ] || echo container ;;
  *Config.Image*) echo "$IMAGE" ;;
  *Health*) echo "$HEALTH" ;;
  *inspect*) echo sha256:running ;;
  *pg_dump*) echo backup ;;
  *pg_restore*) grep -q backup && [ -z "${BAD_DUMP:-}" ] ;;
esac
"""


class ReleaseGuardTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.base = Path(temp.name)
        for name in ("app", "bin"):
            (self.base / name).mkdir()
        self.write("bin/docker", DOCKER)
        self.write("bin/curl", '#!/usr/bin/env bash\nprintf %s "$CODE"\n')
        self.write("app/.env", "SECRET=never-copied\nCOMPOSE_FILE=deploy/aws/compose.yml\n")
        self.write("app/server-only.txt", "kept")

    def write(self, name, text):
        path = self.base / name
        path.write_bytes(text.encode())
        path.chmod(0o755)

    def run_guard(self, action, **extra):
        env = {**os.environ, "APP_DIR": (self.base / "app").as_posix(), "BACKUP_DIR": (self.base / "backups").as_posix(),
               "CALLS": (self.base / "calls").as_posix(), "IMAGE": "dental-ms3-agenda:prod", "HEALTH": "healthy", "CODE": "401",
               "ATTEMPTS": "2", "INTERVAL": "0", "STUBS": (self.base / "bin").as_posix(), **extra}
        # Same transport as the workflow: the script itself arrives on standard input.
        # The cd/pwd pair turns a Windows drive path into one GNU tar does not read as a remote host.
        prefix = 'PATH="$(cd "$STUBS" && pwd):$PATH"; BACKUP_DIR="$(cd "$STUBS/.." && pwd)/backups"\n'
        result = subprocess.run([shutil.which("bash"), "-s", action], input=prefix.encode() + SCRIPT.read_bytes(),
                                capture_output=True, env=env, timeout=60)
        calls = self.base / "calls"
        return result.returncode, result.stdout.decode(), result.stderr.decode(), calls.read_text() if calls.exists() else ""

    def backups(self):
        folder = self.base / "backups"
        return sorted(p.name.split("Z", 1)[-1] for p in folder.iterdir()) if folder.exists() else []

    def test_prepare_keeps_image_and_backups(self):
        code, out, err, calls = self.run_guard("prepare")
        self.assertEqual((code, err), (0, ""))
        self.assertRegex(out, r"^Prepared \d{8}T\d{6}Z\n$")
        self.assertIn("image tag sha256:running dental-ms3-agenda:previous", calls)
        self.assertEqual(self.backups(), ["-source.tgz", "previous"])
        archive = next((self.base / "backups").glob("*.tgz"))
        import tarfile
        with tarfile.open(archive) as tar:
            names = tar.getnames()
        self.assertIn("./server-only.txt", names)
        self.assertNotIn("./.env", names)

    def test_prepare_refuses_the_development_stack(self):
        self.write("app/.env", "SECRET=never-printed\n")
        code, out, err, calls = self.run_guard("prepare")
        self.assertEqual((code, out, err, calls), (1, "", "Refused: .env does not select the production compose file\n", ""))
        self.assertEqual(self.backups(), [])

    def test_prepare_refuses_a_stopped_service(self):
        code, _, err, _ = self.run_guard("prepare", STOPPED="1")
        self.assertEqual((code, err), (1, "Refused: ms3-agenda is not running\n"))

    def test_verify_accepts_a_healthy_release(self):
        self.run_guard("prepare")
        code, out, err, calls = self.run_guard("verify")
        self.assertEqual((code, out, err), (0, "Healthy\n", ""))
        self.assertNotIn("--no-build", calls)

    def test_verify_restores_the_previous_image(self):
        self.run_guard("prepare")
        code, _, err, calls = self.run_guard("verify", HEALTH="unhealthy", CODE="502")
        self.assertEqual((code, err), (1, "Unhealthy release: previous image restored\n"))
        self.assertIn("image tag dental-ms3-agenda:previous dental-ms3-agenda:prod", calls)
        self.assertTrue(calls.rstrip().endswith("compose up -d --no-build ms3-agenda ml-service"))

    def test_workflow_guards_the_release(self):
        text = WORKFLOW.read_text(encoding="utf-8")
        steps = [text.index(s) for s in ("remote prepare", "rsync -az --delete", "docker compose up -d --build", "remote verify")]
        self.assertEqual(steps, sorted(steps))
        self.assertIn("workflow_dispatch:", text)
        self.assertNotIn("push:", text)


if __name__ == "__main__":
    unittest.main()
