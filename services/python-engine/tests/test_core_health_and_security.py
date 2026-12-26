"""Kiểm thử tầng Core: Health check, X-Internal-Token fail-closed và Path-Jail đa thư mục."""

from __future__ import annotations

import os
from pathlib import Path

import pytest
from fastapi.testclient import TestClient

from app.core.security import PathSecurityError, resolve_safe_path
from app.main import create_app


@pytest.fixture()
def isolated_env(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    jail = tmp_path / "imposition"
    jail.mkdir(parents=True, exist_ok=True)
    (jail / "templates").mkdir(parents=True, exist_ok=True)
    (jail / "templates" / "bon-330x420.pdf").write_bytes(b"%PDF-1.5\n%%EOF\n")

    # Tạo file nhạy cảm bên ngoài jail để kiểm thử chặn path traversal
    (tmp_path / ".env").write_text("APP_KEY=secret\n", encoding="utf-8")
    sibling = tmp_path / "imposition-evil"
    sibling.mkdir(parents=True, exist_ok=True)
    (sibling / "leak.txt").write_text("forbidden", encoding="utf-8")

    monkeypatch.delenv("IMPOSITION_ALLOWED_BASE_DIR", raising=False)
    monkeypatch.delenv("IMPOSITION_ENGINE_TOKEN", raising=False)
    monkeypatch.setenv("PYTHON_ENGINE_ALLOWED_BASE_DIRS", str(jail))
    monkeypatch.setenv("PYTHON_ENGINE_TOKEN", "test-secret-token-123")
    return jail


def test_health_endpoint_works_without_token(isolated_env: Path) -> None:
    client = TestClient(create_app())
    res = client.get("/health")

    assert res.status_code == 200
    body = res.json()
    assert body["status"] == "ok"
    assert body["service"] == "malibu-python-engine"
    assert "imposition" in body["features"]
    assert body["storage_ready"] is True
    assert body["token_configured"] is True


def test_protected_endpoint_rejects_missing_and_invalid_token(isolated_env: Path) -> None:
    client = TestClient(create_app())

    res_missing = client.post("/internal/verify-path", json={"path": "templates/bon-330x420.pdf"})
    assert res_missing.status_code == 401

    res_wrong = client.post(
        "/internal/verify-path",
        headers={"X-Internal-Token": "wrong-token"},
        json={"path": "templates/bon-330x420.pdf"},
    )
    assert res_wrong.status_code == 401


def test_protected_endpoint_fails_closed_when_token_unconfigured(
    isolated_env: Path,
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    monkeypatch.setenv("PYTHON_ENGINE_TOKEN", "")
    client = TestClient(create_app())

    res = client.post(
        "/internal/verify-path",
        headers={"X-Internal-Token": "anything"},
        json={"path": "templates/bon-330x420.pdf"},
    )
    assert res.status_code == 503


def test_protected_endpoint_accepts_valid_token_and_safe_path(isolated_env: Path) -> None:
    client = TestClient(create_app())
    res = client.post(
        "/internal/verify-path",
        headers={"X-Internal-Token": "test-secret-token-123"},
        json={"path": "templates/bon-330x420.pdf", "must_exist": True},
    )

    assert res.status_code == 200
    assert res.json() == {
        "ok": True,
        "relative_path": "templates/bon-330x420.pdf",
        "exists": True,
    }


def test_multi_directory_path_jail_and_legacy_env_fallback(
    tmp_path: Path,
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    dir_a = tmp_path / "imposition"
    dir_b = tmp_path / "pdf-tools"
    dir_a.mkdir(parents=True, exist_ok=True)
    dir_b.mkdir(parents=True, exist_ok=True)
    file_b = dir_b / "sample.pdf"
    file_b.write_bytes(b"%PDF-1.5\n%%EOF\n")

    monkeypatch.delenv("PYTHON_ENGINE_TOKEN", raising=False)
    monkeypatch.delenv("IMPOSITION_ALLOWED_BASE_DIR", raising=False)
    monkeypatch.setenv("IMPOSITION_ENGINE_TOKEN", "legacy-token-ok")
    monkeypatch.setenv("PYTHON_ENGINE_ALLOWED_BASE_DIRS", f"{dir_a},{dir_b}")

    client = TestClient(create_app())
    res = client.post(
        "/internal/verify-path",
        headers={"X-Internal-Token": "legacy-token-ok"},
        json={"path": str(file_b), "must_exist": True},
    )
    assert res.status_code == 200
    assert res.json() == {
        "ok": True,
        "relative_path": "sample.pdf",
        "exists": True,
    }


@pytest.mark.parametrize(
    "bad_path",
    [
        "../../.env",
        "../.env",
        "templates/../../.env",
        "../imposition-evil/leak.txt",
        "",
        "   ",
        ".",
        "templates/bad\x00file.pdf",
    ],
)
def test_path_jail_blocks_traversal_and_invalid_paths(isolated_env: Path, bad_path: str) -> None:
    with pytest.raises(PathSecurityError):
        resolve_safe_path(bad_path, base_dir=isolated_env)


def test_path_jail_blocks_traversal_over_http(isolated_env: Path) -> None:
    client = TestClient(create_app())

    for bad_path in ["../../.env", str(isolated_env.parent / ".env"), "../imposition-evil/leak.txt"]:
        res = client.post(
            "/internal/verify-path",
            headers={"X-Internal-Token": "test-secret-token-123"},
            json={"path": bad_path},
        )
        assert res.status_code == 403, f"Expected 403 for {bad_path}, got {res.status_code}"


def test_path_jail_blocks_symlink_escape_when_supported(isolated_env: Path) -> None:
    outside_file = isolated_env.parent / ".env"
    link_path = isolated_env / "sneaky-link.env"

    try:
        os.symlink(outside_file, link_path)
    except (OSError, NotImplementedError):
        pytest.skip("Windows không cấp quyền tạo symlink trong môi trường hiện tại.")

    with pytest.raises(PathSecurityError):
        resolve_safe_path(link_path, base_dir=isolated_env)
