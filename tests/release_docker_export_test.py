"""Exercise the handoff validator against a real, network-free Docker export."""
import json
from pathlib import Path
import runpy
import subprocess
import tarfile
import tempfile
import unittest
from uuid import uuid4

ROOT = Path(__file__).resolve().parents[1]


class ReleaseDockerExportTest(unittest.TestCase):
    def test_save_four_synthetic_images_for_the_tested_platform(self):
        endpoint = subprocess.check_output(
            ["docker", "context", "inspect", "--format", "{{.Endpoints.docker.Host}}"], text=True,
        ).strip()
        self.assertTrue(endpoint.startswith("unix:///"), "the export test requires a local Docker socket")
        docker = ["docker", "--host", endpoint]
        platform = subprocess.check_output(
            [*docker, "version", "--format", "{{.Server.Os}}/{{.Server.Arch}}"], text=True,
        ).strip()
        driver_status = subprocess.check_output([*docker, "info", "--format", "{{json .DriverStatus}}"], text=True)
        containerd = "io.containerd.snapshotter.v1" in driver_status
        revision = "a" * 40
        release = runpy.run_path(str(ROOT / "scripts/hfl-release-manifest.py"))
        handoff = runpy.run_path(str(ROOT / "scripts/hfl-release-handoff.py"))
        references = []
        self.addCleanup(lambda: references and subprocess.run(
            [*docker, "image", "rm", *references], capture_output=True, check=False,
        ))

        with tempfile.TemporaryDirectory() as directory:
            workspace = Path(directory)
            context = workspace / "context"
            context.mkdir()
            (context / "Dockerfile").write_text("FROM scratch\nCOPY payload /payload\n")
            services = {}
            first_image_id = None
            for component in ("hfl-php", "hfl-backend", "hfl-frontend", "synthetic-db"):
                reference = f"hfl-export-test-{uuid4().hex}:{component}"
                references.append(reference)
                (context / "payload").write_text(component)
                provenance = containerd and component in ("hfl-frontend", "synthetic-db")
                artifact_format = "true" if component == "hfl-frontend" else "false"
                build_options = ["--provenance=mode=min", "--output",
                                 f"type=image,oci-artifact={artifact_format}"] if provenance else []
                subprocess.run(
                    [*docker, "build", "--quiet", "--network", "none", "--platform", platform, "--tag", reference,
                     "--label", f"org.opencontainers.image.revision={revision}", *build_options, str(context)],
                    stdout=subprocess.DEVNULL, check=True,
                )
                if provenance:
                    # Re-import the full synthetic index so Docker stores its provenance as a referrer.
                    original = workspace / f"{component}-with-provenance.tar"
                    subprocess.run([*docker, "image", "save", "--output", str(original), reference], check=True)
                    subprocess.run([*docker, "image", "rm", reference], stdout=subprocess.DEVNULL, check=True)
                    subprocess.run([*docker, "image", "load", "--input", str(original)],
                                   stdout=subprocess.DEVNULL, check=True)
                inspection = json.loads(subprocess.check_output([*docker, "image", "inspect", reference]))
                image = release["inspected_image"](inspection)
                if first_image_id is None:
                    first_image_id = image["Id"]
                selected = None
                if image.get("Descriptor") is not None:
                    selected = json.loads(subprocess.check_output(
                        [*docker, "image", "inspect", "--platform", platform, image["Id"]],
                    ))
                row = release["image_evidence_row"]("hfl-php", reference, image["Id"], inspection, selected)
                platform_digest = row.split("\t")[-1]
                services[component] = {
                    "reference": reference,
                    "image_id": image["Id"],
                    "platform_manifest_digest": None if platform_digest == "-" else platform_digest,
                }

            archive = workspace / "images.tar"
            # An immutable ID alongside its tag can produce an extra, unnamed OCI reference.
            subprocess.run(
                [*docker, "image", "save", "--platform", platform, "--output", str(archive),
                 *references, first_image_id],
                check=True,
            )
            with tarfile.open(archive) as exported:
                if "index.json" in exported.getnames():
                    index = json.load(exported.extractfile("index.json"))
                    self.assertEqual(index["schemaVersion"], 2)
                    count = len(index["manifests"])
                    if containerd:
                        self.assertEqual(sum("io.containerd.manifest.subject" in item.get("annotations", {})
                                             for item in index["manifests"]), 2)
                    print(f"Docker export has {count} OCI references for {len(services)} tested images")
            handoff["check_images"](archive, {"services": services, "platform": platform})


if __name__ == "__main__":
    unittest.main()
