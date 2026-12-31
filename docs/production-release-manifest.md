# Production release manifest

Production Runtime CI tags the existing PHP backend and Nginx builds with the exact backend checkout SHA, and the frontend build with its reviewed checkout SHA. The Compose smoke test runs those tagged images and resolves MySQL to the repository digest already pulled by CI.

After the smoke test passes, CI records the image references and SHA-256 image IDs from the running containers and checks them against the local image store. It also checks the image revision labels set at build time against the checkout SHAs. The manifest records the tested platform, both source revisions, the SHA-256 of `compose.production.yml`, and the image variables for that Compose file. Workers and the scheduler must use the same image ID as PHP. The same inputs generate identical manifest bytes.

The `image_id` field records the Docker ID shared by the running container and its local image. This is a configuration digest with Docker's classic store and a manifest or index digest with the containerd store. The `platform_manifest_digest` field records the independently inspected platform manifest on containerd. The `registry_digest` field records the upstream MySQL digest used in Compose and is null for the unpublished PHP, Nginx, and frontend builds.

## Offline verification

Use the Compose file from the recorded backend revision and resolve it with all profiles enabled, the manifest's image variables, and placeholder values for the other required settings. Use `docker compose --profile '*' -f compose.production.yml config --no-env-resolution --format json` to render it without starting containers. CI retains only the `image`, `pull_policy`, and `profiles` fields for each service under `services`.

Schema version 2 evidence has one tab-separated line per service with its name, the image reference from the container, the image ID from the container, the image ID from the local image store, the platform (for example `linux/amd64`), the `org.opencontainers.image.revision` build label, and the selected platform manifest digest. Use `-` for the upstream MySQL image's revision and for the platform manifest digest in the classic image store. Capture the evidence from the tested containers before image export and use independently known source revisions.

```sh
python3 scripts/hfl-release-manifest.py verify \
  --manifest release-manifest.json \
  --backend-revision "$tested_backend_sha" \
  --frontend-revision "$tested_frontend_sha" \
  --compose-config compose-images.json \
  --evidence image-evidence.tsv
```

Use `create` in place of `verify` to generate a manifest from the same inputs. Both commands operate on local files. CI keeps the manifest and evidence in its temporary directory. Release publication and deployment stay disabled.
