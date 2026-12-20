<?php

namespace App\Filament\Resources\Directives;

use App\Filament\Resources\Directives\Pages\CreateDirective;
use App\Filament\Resources\Directives\Pages\EditDirective;
use App\Filament\Resources\Directives\Pages\ListDirectives;
use App\Filament\Resources\Directives\Pages\ViewDirective;
use App\Filament\Resources\Directives\RelationManagers\RecipientsRelationManager;
use App\Filament\Resources\Directives\Schemas\DirectiveForm;
use App\Filament\Resources\Directives\Tables\DirectivesTable;
use App\Models\Directives\Directive;
use App\Models\User;
use App\Services\CompanyAuthorizationService;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DirectiveResource extends Resource
{
    protected static ?string $model = Directive::class;

    protected static ?int $navigationSort = 4;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-megaphone';

    public static function getModelLabel(): string
    {
        return __('directives.models.directive.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('directives.models.directive.plural');
    }

    public static function getNavigationLabel(): string
    {
        return __('navigation.directives_and_policies');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('navigation.system_group');
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with(['category', 'creator:id,name']);

        $user = auth()->user();

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query->withCount(['recipients', 'acknowledgedRecipients']);
        }

        $accessibleCompanyIds = static::directiveScopeCompanyIds($user);

        $scopeRecipients = fn (Builder $recipientQuery) => static::scopeRecipientsQuery($recipientQuery, $user);

        $query->withCount([
            'recipients' => $scopeRecipients,
            'acknowledgedRecipients' => $scopeRecipients,
        ]);

        if ($accessibleCompanyIds !== []) {
            return $query->where(function (Builder $q) use ($user, $accessibleCompanyIds): void {
                $q->where('created_by', $user->id)
                    ->orWhereHas('recipients.employee', fn (Builder $emp) => $emp->whereIn('company_id', $accessibleCompanyIds));
            });
        }

        return $query->where('created_by', $user->id);
    }

    /**
     * @return list<int>
     */
    protected static function directiveScopeCompanyIds(User $user): array
    {
        $auth = app(CompanyAuthorizationService::class);
        $ids = $auth->managedCompanyIds($user);

        if ($auth->hasExplicitPermission($user, 'view_any_directive')) {
            $ids = array_merge($ids, $auth->accessibleCompanyIds($user));
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Restrict directive recipients to the user's authorized companies unless the user
     * is a Super Admin or the creator of the directive.
     */
    public static function scopeRecipientsQuery(Builder $query, ?User $user, ?Directive $directive = null): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        if ($directive !== null && (int) $directive->created_by === (int) $user->id) {
            return $query;
        }

        $accessibleCompanyIds = static::directiveScopeCompanyIds($user);

        if ($directive !== null) {
            if ($accessibleCompanyIds === []) {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereHas('employee', fn (Builder $emp) => $emp->whereIn('company_id', $accessibleCompanyIds));
        }

        return $query->where(function (Builder $q) use ($user, $accessibleCompanyIds): void {
            $q->whereHas('directive', fn (Builder $d) => $d->where('created_by', $user->id));

            if ($accessibleCompanyIds !== []) {
                $q->orWhereHas('employee', fn (Builder $emp) => $emp->whereIn('company_id', $accessibleCompanyIds));
            }
        });
    }

    public static function form(Schema $schema): Schema
    {
        return DirectiveForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DirectivesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            RecipientsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDirectives::route('/'),
            'create' => CreateDirective::route('/create'),
            'view' => ViewDirective::route('/{record}'),
            'edit' => EditDirective::route('/{record}/edit'),
        ];
    }
}
