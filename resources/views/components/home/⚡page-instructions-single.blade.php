<?php

use App\Models\Instruction;
use Livewire\Component;

new class extends Component
{
    public Instruction $instruction;

    public function mount(Instruction $instruction): void
    {
        $this->instruction = $instruction;
        $this->authorizeInstruction();
        $this->instruction->increment('views_count');
    }

    public function hydrate(): void
    {
        $this->instruction->refresh();
        $this->authorizeInstruction();
    }

    protected function authorizeInstruction(): void
    {
        abort_unless($this->instruction->status === 'published' && $this->instruction->is_public, 404);
        if ($this->instruction->instruction_category_id !== null) {
            $category = $this->instruction->category;
            abort_unless($category?->is_active && ($category->parent_id === null || $category->parent?->is_active), 404);
        }
    }
};
?>

<x-slot:header><span class="sr-only">Инструкция</span></x-slot:header>
<div class="tris-mobile-instruction min-h-full bg-white" data-tris-instruction-page>
    <x-instruction-reader :instruction="$instruction" />
</div>
