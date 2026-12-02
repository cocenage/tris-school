<form action="{{ route('logout') }}" method="POST" data-auth-form>
    @csrf
    <button class="tris-auth-button tris-auth-secondary" type="submit" data-busy-text="Выходим…">Выйти</button>
</form>
