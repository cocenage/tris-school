@props(['options', 'selected', 'comment', 'attachments', 'subject', 'commentLabel', 'placeholder', 'compact' => false])
<div class="space-y-6">
    <x-mobile.request-topic :options="$options" :selected="$selected" :label="$subject" />
    <x-mobile.request-editor :comment="$comment" :attachments="$attachments" :label="$commentLabel" :placeholder="$placeholder" :compact="$compact" />
</div>
