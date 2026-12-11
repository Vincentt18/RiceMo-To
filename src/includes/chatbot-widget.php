<?php
// The widget's styles are inlined instead of loaded with a <link> to /assets/css/chat-widget.css.
// Ad/annoyance blockers commonly block URLs containing "chat-widget", and a partly extracted
// upload can miss the file. Without those styles the panel showed permanently open but inert
// (unclickable). The panel is also `hidden` by default, so it can never get stuck open.
$chatWidgetCssPath = __DIR__ . '/../../public/assets/css/chat-widget.css';
$chatWidgetCss = is_readable($chatWidgetCssPath) ? (string)file_get_contents($chatWidgetCssPath) : '';
?>
<style nonce="<?= h(csp_nonce()) ?>"><?= $chatWidgetCss ?>
.chat-widget .chat-panel[hidden]{display:none!important}
</style>
<aside class="chat-widget" data-chat-widget aria-label="Rice Mo’To assistant">
  <section id="rice-moto-chat-panel" class="chat-panel" data-chat-panel role="dialog" aria-modal="false" aria-labelledby="rice-moto-chat-title" hidden>
    <div class="chat-head"><strong id="rice-moto-chat-title">Support Team</strong><button type="button" data-chat-close aria-label="Close chat">×</button></div>
    <div class="chat-messages is-empty" data-chat-messages>
      <div class="chat-welcome">
        <span class="chat-welcome-icon" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="20" height="20"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z"></path><path d="M4.5 20a7.5 7.5 0 0 1 15 0"></path></svg>
        </span>
        <p class="chat-bot">Hello! How can I help you?</p>
      </div>
    </div>
    <div class="chat-chips"><button type="button" data-chat-suggest="Track my order">Track my order</button><button type="button" data-chat-suggest="Best sellers">Best sellers</button><button type="button" data-chat-suggest="Store hours">Store hours</button><button type="button" data-chat-suggest="Delivery rates">Delivery rates</button></div>
    <form class="chat-form" data-chat-form><span class="chat-attachment-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="19" height="19"><path d="m21.4 11.1-8.8 8.8a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8l8.5-8.5"></path></svg></span><input name="message" maxlength="500" placeholder="Type your message..." required aria-label="Type your message"><button type="submit" aria-label="Send message"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="m22 2-7 20-4-9-9-4Z"></path><path d="M22 2 11 13"></path></svg></button></form>
  </section>
  <button class="chat-toggle" type="button" data-chat-toggle aria-label="Open support chat" aria-controls="rice-moto-chat-panel" aria-expanded="false" title="Chat with support">
    <svg class="chat-toggle-icon chat-toggle-bubble" viewBox="0 0 24 24" width="27" height="27" aria-hidden="true"><path d="M20 11.5a7.5 7.5 0 0 1-7.5 7.5H6l-3 2 1-4.5A7.5 7.5 0 1 1 20 11.5Z"></path><path d="M8 11h.01M12 11h.01M16 11h.01"></path></svg>
    <svg class="chat-toggle-icon chat-toggle-close" viewBox="0 0 24 24" width="27" height="27" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"></path></svg>
  </button>
</aside>
