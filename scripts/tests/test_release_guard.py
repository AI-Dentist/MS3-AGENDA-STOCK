"""Exercise the production release guard with stub docker and curl commands."""
import os
import shutil
import subprocess
import tempfile
import textwrap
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
  'image tag '*' sha256:'*) echo 'refusing to create an ambiguous tag' >&2; exit 1 ;;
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

    def test_prepare_names_the_rollback_images_after_the_compose_services(self):
        # A release activated by hand runs a bare image ID, which docker refuses as a tag name.
        code, out, err, calls = self.run_guard("prepare", IMAGE="sha256:94c56ec9")
        self.assertEqual((code, err), (0, ""))
        self.assertRegex(out, r"^Prepared \d{8}T\d{6}Z\n$")
        self.assertIn("image tag sha256:running dental-ms3-agenda:previous", calls)
        self.assertIn("image tag sha256:running dental-ms3-ml-service:previous", calls)
        self.assertEqual((self.base / "backups/previous").read_text(), "dental-ms3-agenda:prod\ndental-ms3-ml-service:prod\n")

    def test_prepare_refuses_the_development_stack(self):
        self.write("app/.env", "SECRET=never-printed\n")
        code, out, err, calls = self.run_guard("prepare")
        self.assertEqual((code, out, err, calls), (1, "", "Refused: .env does not select the production compose file\n", ""))
        self.assertEqual(self.backups(), [])

    def test_prepare_keeps_the_rollback_image_when_the_current_release_is_unhealthy(self):
        self.run_guard("prepare")
        for broken in ({"HEALTH": "unhealthy", "CODE": "502"}, {"STOPPED": "1", "CODE": "502"}):
            code, out, _, calls = self.run_guard("prepare", IMAGE="broken:bad", **broken)
            self.assertEqual(code, 0)
            self.assertIn("Current release is unhealthy: rollback image left unchanged\n", out)
            self.assertNotIn("broken:previous", calls)
        self.assertNotIn("broken", (self.base / "backups/previous").read_text())

    def test_verify_reports_a_missing_rollback_image(self):
        self.run_guard("prepare", HEALTH="unhealthy", CODE="502")
        code, _, err, _ = self.run_guard("verify", HEALTH="unhealthy", CODE="502")
        self.assertEqual((code, err), (1, "Unhealthy release: no rollback image\n"))

    def run_workflow(self, preflight=0):
        self.write("bin/ssh", '#!/usr/bin/env bash\necho "ssh $*" >> "$CALLS"\n'
                   'case "$*" in *"config --quiet"*) exit "$PREFLIGHT" ;; *--build*) exit 7 ;; esac\n')
        for name in ("rsync", "ssh-keyscan"):
            self.write(f"bin/{name}", "#!/usr/bin/env bash\n")
        step = textwrap.dedent(WORKFLOW.read_text(encoding="utf-8").split("run: |\n")[-1])
        env = {**os.environ, "HOME": self.base.as_posix(), "STUBS": (self.base / "bin").as_posix(),
               "CALLS": (self.base / "calls").as_posix(), "SSH_KEY": "x", "AWS_SSH_KEY": "x", "AWS_HOST": "h", "AWS_USER": "u", "DEPLOY_PATH": "/d"}
        env["PREFLIGHT"] = str(preflight)
        return subprocess.run([shutil.which("bash"), "-e", "-s"], input=('PATH="$(cd "$STUBS" && pwd):$PATH"\n' + step).encode(),
                                capture_output=True, env=env, cwd=ROOT, timeout=60)

    def test_preflight_rejects_a_wrong_realm_key_without_touching_the_running_service(self):
        self.write("bin/docker", """#!/usr/bin/env bash
echo "${1:-} ${2:-}" >> "$CALLS"
[ "$1 $2" = 'compose run' ] || exit 9
exec php
""")
        code, out, err, calls = self.run_guard("preflight", KEYCLOAK_PUBLIC_KEY="wrong")
        self.assertEqual((code, out, err), (1, "", "Refused: unexpected production realm public key\n"))
        self.assertEqual(calls, "compose run\n")
        self.assertEqual(self.backups(), [])

    def test_invalid_config_stops_before_recreation_or_rollback(self):
        result = self.run_workflow(preflight=8)
        self.assertEqual((result.returncode, result.stdout, result.stderr), (8, b"", b""))
        calls = (self.base / "calls").read_text()
        self.assertIn("docker compose -f deploy/aws/compose.yml config --quiet", calls)
        self.assertNotIn("--build", calls)
        self.assertNotIn("bash -s verify", calls)

    def test_failed_deploy_still_verifies_and_fails_the_job(self):
        result = self.run_workflow()
        self.assertEqual(result.returncode, 7, result.stderr)
        self.assertTrue((self.base / "calls").read_text().rstrip().endswith("bash -s verify"))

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
        self.assertIn("--exclude application-backups ", text)
        steps = [text.index(s) for s in ("remote prepare", "remote preflight", "rsync -az --delete", "docker compose up -d --build", "remote verify")]
        self.assertEqual(steps, sorted(steps))
        self.assertIn("workflow_dispatch:", text)
        self.assertNotIn("push:", text)


if __name__ == "__main__":
    unittest.main()
