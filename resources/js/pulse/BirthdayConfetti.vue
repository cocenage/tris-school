<script setup>
import { onMounted, onBeforeUnmount, ref } from 'vue';

const canvas = ref(null);
let frame = 0;
const colors = ['#4198f5', '#ffca45', '#ed6c91', '#9168e8', '#4bc9a0', '#f58a45'];

onMounted(() => {
    const node = canvas.value;
    if (!node || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) return;
    const { width: w, height: h } = node.getBoundingClientRect();
    const ctx = node.getContext('2d');
    if (!ctx || !w || !h) return;
    const dpr = Math.min(window.devicePixelRatio || 1, 2);
    node.width = Math.round(w * dpr);
    node.height = Math.round(h * dpr);
    ctx.scale(dpr, dpr);
    const scale = Math.max(.75, Math.min(1.25, w / 390));
    const pieces = Array.from({ length: 120 }, (_, i) => {
        const side = i % 2;
        return {
            x: side ? w + 8 : -8, y: h * (.59 + Math.random() * .12),
            vx: (side ? -1 : 1) * (2.1 + Math.random() * 6.8) * scale,
            vy: (-7 - Math.random() * 10) * scale, gravity: (.09 + Math.random() * .065) * scale,
            rotation: Math.random() * Math.PI * 2, spin: (Math.random() - .5) * .24,
            phase: Math.random() * Math.PI * 2, size: (3 + Math.random() * 5) * scale,
            color: colors[i % colors.length], delay: Math.random() * 17, type: i % 5,
        };
    });
    const start = performance.now();
    function draw(now) {
        const t = (now - start) / 16.67;
        ctx.clearRect(0, 0, w, h);
        for (const p of pieces) {
            const age = t - p.delay;
            if (age < 0) continue;
            const x = p.x + p.vx * age * .75 + Math.sin(age * .065 + p.phase) * 14;
            const y = p.y + p.vy * age + p.gravity * age * age / 2;
            if (y > h + 20) continue;
            ctx.save();
            ctx.translate(x, y);
            ctx.rotate(p.rotation + age * p.spin);
            ctx.globalAlpha = Math.max(0, Math.min(1, (220 - age) / 40));
            ctx.fillStyle = p.color;
            ctx.scale(Math.cos(age * .14 + p.phase), 1);
            if (p.type === 0) {
                ctx.beginPath();
                ctx.arc(0, 0, p.size * .6, 0, Math.PI * 2);
                ctx.fill();
            } else if (p.type === 1) {
                ctx.beginPath();
                for (let j = 0; j < 10; j++) {
                    const angle = j * Math.PI / 5 - Math.PI / 2;
                    const radius = j % 2 ? p.size * .4 : p.size;
                    const px = Math.cos(angle) * radius, py = Math.sin(angle) * radius;
                    if (j === 0) ctx.moveTo(px, py); else ctx.lineTo(px, py);
                }
                ctx.closePath();
                ctx.fill();
            } else {
                ctx.fillRect(-p.size / 2, -p.size * .85, p.size, p.size * 1.7);
                ctx.fillStyle = '#ffffff45';
                ctx.fillRect(-p.size / 2, -p.size * .85, p.size * .3, p.size * 1.7);
            }
            ctx.restore();
        }
        if (t < 230) frame = requestAnimationFrame(draw);
        else ctx.clearRect(0, 0, w, h);
    }
    frame = requestAnimationFrame(draw);
});
onBeforeUnmount(() => cancelAnimationFrame(frame));
</script>

<template>
    <canvas ref="canvas" class="tris-birthday-confetti" aria-hidden="true"></canvas>
</template>

<style scoped>
.tris-birthday-confetti{position:absolute;inset:0;width:100%;height:100%;z-index:20;pointer-events:none}
@media(prefers-reduced-motion:reduce){.tris-birthday-confetti{display:none}}
</style>
