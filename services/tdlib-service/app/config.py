from functools import lru_cache
from pathlib import Path

from pydantic import Field
from pydantic_settings import BaseSettings, SettingsConfigDict


class Settings(BaseSettings):
    model_config = SettingsConfigDict(
        env_file=".env",
        env_file_encoding="utf-8",
        extra="ignore",
        populate_by_name=True,
    )

    telegram_api_id: int = Field(default=0, alias="TELEGRAM_API_ID")
    telegram_api_hash: str = Field(default="", alias="TELEGRAM_API_HASH")
    internal_token: str = Field(default="", alias="TDLIB_INTERNAL_TOKEN")
    webhook_url: str = Field(
        default="http://web/internal/tdlib/events", alias="TDLIB_WEBHOOK_URL"
    )
    webhook_secret: str = Field(default="", alias="TDLIB_WEBHOOK_SECRET")
    sessions_dir: Path = Field(default=Path("/data/sessions"), alias="TDLIB_SESSIONS_DIR")
    tdlib_library_path: str | None = Field(default=None, alias="TDLIB_LIBRARY_PATH")
    log_level: str = Field(default="INFO", alias="TDLIB_LOG_LEVEL")
    request_timeout_seconds: float = Field(
        default=15.0, alias="TDLIB_REQUEST_TIMEOUT_SECONDS"
    )


@lru_cache
def get_settings() -> Settings:
    return Settings()
