@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ \App\Pipstream\PublicUrl::to('/icons/email-logo.png') }}" width="240" height="40" alt="{{ trim(strip_tags($slot)) ?: 'PipStream' }}" style="display: block; height: 40px; width: 240px; max-width: 100%; border: 0;">
</a>
</td>
</tr>
