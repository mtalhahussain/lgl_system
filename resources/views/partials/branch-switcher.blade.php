@php($branchContext = app(\App\Support\BranchContext::class))
@if($branchContext->canSwitch())
    <div class="nav-item dropdown branch-switcher">
        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Active branch: {{ $branchContext->label() }}. Change branch">
            <i class="fas fa-code-branch me-1" aria-hidden="true"></i><span class="branch-switcher-label">{{ $branchContext->label() }}</span>
        </a>
        <ul class="dropdown-menu dropdown-menu-end">
            <li><h6 class="dropdown-header">Work in branch</h6></li>
            @if($branchContext->showsAllOption())
                <li>
                    <form method="POST" action="{{ route('branch-context.switch') }}">
                        @csrf
                        <button type="submit" name="branch" value="all" class="dropdown-item {{ $branchContext->isAll() ? 'active' : '' }}" @if($branchContext->isAll()) aria-current="true" @endif>
                            <i class="fas fa-layer-group me-2" aria-hidden="true"></i>All branches <small class="text-muted">(view only)</small>
                        </button>
                    </form>
                </li>
            @endif
            @foreach($branchContext->activeBranches() as $branch)
                <li>
                    <form method="POST" action="{{ route('branch-context.switch') }}">
                        @csrf
                        <button type="submit" name="branch" value="{{ $branch->id }}" class="dropdown-item {{ $branchContext->id() === $branch->id ? 'active' : '' }}" @if($branchContext->id() === $branch->id) aria-current="true" @endif>
                            {{ $branch->name }} <small class="{{ $branchContext->id() === $branch->id ? '' : 'text-muted' }}">{{ $branch->code }}</small>
                        </button>
                    </form>
                </li>
            @endforeach
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" href="{{ route('branches.index') }}"><i class="fas fa-cog me-2" aria-hidden="true"></i>Manage branches</a></li>
        </ul>
    </div>
@elseif($branchContext->token() && $branchContext->id())
    <div class="nav-item branch-switcher"><span class="nav-link" title="Your branch"><i class="fas fa-code-branch me-1" aria-hidden="true"></i><span class="branch-switcher-label">{{ $branchContext->label() }}</span></span></div>
@endif
