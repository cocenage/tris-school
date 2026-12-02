@props(['progress' => 14, 'state' => 'login', 'label' => 'Авторизация'])
<div class="tris-auth-wave" data-tris-auth-wave data-wave-state="{{ $state }}"
    style="--wave-progress: {{ max(0, min(100, (int) $progress)) }}%"
    role="progressbar" aria-label="{{ $label }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ max(0, min(100, (int) $progress)) }}">
    <div class="tris-auth-wave-track" aria-hidden="true">
        <div class="tris-auth-wave-water">
            <svg viewBox="0 0 720 230" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
                <path fill="#b7e8ff" d="M-60 128 C85 2 145 28 240 112 S390 218 490 112 S620 8 780 106 L780 186 C620 104 590 212 490 202 S330 76 240 158 S90 228 -60 190Z"/>
                <path fill="#278fd0" opacity=".9" d="M-60 154 C75 52 147 40 240 128 S380 228 490 138 S615 38 780 128 L780 177 C625 111 575 218 490 197 S350 106 240 174 S90 236 -60 205Z"/>
                <path fill="#164f9e" opacity=".92" d="M-60 173 C66 99 139 62 240 144 S380 224 490 156 S618 85 780 145 L780 178 C620 130 576 208 490 194 S357 134 240 181 S85 226 -60 204Z"/>
                <path fill="#f5fcff" opacity=".95" d="M-60 110 C80 8 151 12 240 92 S390 179 490 87 S620 -5 780 96 L780 113 C620 13 594 62 490 111 S355 190 240 118 S82 34 -60 135Z"/>
            </svg>
        </div>
    </div>
    <span class="tris-auth-wave-caption" aria-hidden="true">{{ $label }}</span>
</div>
