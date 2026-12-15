# Smart Advisor Plugin (v7.0.0)

Smart Advisor AI Agent 7.0.0 for WordPress & WooCommerce:
- **Hybrid Agent Core (`SA_Agent_Core`)**: Deterministic fast-path guards + `Core_Gemini` (`NewAPI -> Ollama -> Gemini`) JSON router with strict anti-hallucination URL filtering and local Arabic fallback.
- **Verified Commerce Tools (`SA_Agent_Commerce_Tools`)**: Explicit customer confirmation (`sa_agent_pending_actions`) and single-use HMAC cart activation links, ownership-verified WooCommerce order lookup, and group-chat protection.
- **Meta WhatsApp Cloud API + Coexistence (`SA_Meta_WhatsApp_Webhook`, `SA_WhatsApp_Outbox`, `SA_WhatsApp_Card_Builder`)**:
  - Rich product image cards (`cta_url`), interactive buttons/lists, automatic plain-text downgrade on rejection, and Web Chat CDN image fix.
  - Plugin-only delivery modes (`auto_api`, `draft_only`, `schedule_hybrid`), `smb_message_echoes` auto-closing & human cooldown, WP-Cron retry queue, and Admin Outbox & Agent Decisions dashboard (`SA_WhatsApp_Outbox_Admin`).
- **AutoMate AI Compatibility**: Existing `/whatsapp/reply` and `/whatsapp/assistant/*` routes preserved intact.

See `CHANGELOG-7.0.0-AR.txt` for Arabic rollout, configuration, and server test instructions.
