# azurlanebob/laravel-api

**Laravel 13 + Swoole (Octane) Core Business API & Chat Hot-Path Benchmark Service**

本倉庫為 **azurlanebob** 系統的核心業務 API 服務，同時包含與 `azurlanebob/go-chat` 進行效能對照的熱點模組 (`app/Modules/ChatHotPath/`)。

## 核心設計

- **Runtime**：PHP 8.4 Alpine + **Laravel Octane (Swoole)** 常駐記憶體引擎
- **結構化日誌**：預設輸出 JSON 格式至 `stderr` (`LOG_CHANNEL=stderr_json`)，供 New Relic 攝取
- **熱點模組隔離**：`app/Modules/ChatHotPath/` 實作與 [OpenAPI 3.1 契約](https://github.com/azurlanebob/docs/blob/main/specs/openapi.yaml) 100% 一致的游標分頁查詢：
  - 最新訊息（無 `before_id`）優先讀取 **Redis Sentinel** 熱快取
  - 歷史翻頁以 `(room_id, id)` 游標分頁查詢 **TiDB**（嚴禁 `OFFSET`）
- **Container-First & Zero Secrets**：本機無需安裝 PHP/Composer，所有開發與測試皆在容器內執行；所有正式機密由 **Infisical** 動態注入。

## API 端點（OpenAPI 3.1 契約）

| Method | Path | Description |
| :--- | :--- | :--- |
| `GET` | `/healthz` | Liveness / Readiness 探針（回傳 `engine: "laravel-swoole"`） |
| `GET` | `/v1/rooms/{roomId}/messages` | 聊天室訊息游標分頁查詢（支援 `before_id`、`limit` 1..100） |

## 容器化開發與測試

```bash
# 啟動 Swoole 開發容器 (Port 8080)
docker compose up --build

# 在容器內執行 PHPUnit 測試
docker compose run --rm laravel-api php artisan test
```
