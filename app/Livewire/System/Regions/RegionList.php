<?php

declare(strict_types=1);

namespace App\Livewire\System\Regions;

use App\Enums\Capability;
use App\Livewire\Concerns\AuthorizesRegionsSection;
use App\Models\GeoRegion;
use App\Services\Geo\Exceptions\AddressNotFoundException;
use App\Services\Geo\Exceptions\GeocoderUnavailableException;
use App\Services\Geo\Exceptions\InvalidGeometryException;
use App\Services\Geo\RegionChecker;
use App\Support\RegionsSectionAccess;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;
use Livewire\Component;

class RegionList extends Component implements HasActions, HasSchemas, HasTable
{
    use AuthorizesRegionsSection;
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    protected function regionsCapability(): Capability
    {
        return Capability::RegionsView;
    }

    public function table(Table $table): Table
    {
        $canManage = RegionsSectionAccess::allows(Capability::RegionsManage);

        return $table
            ->query(fn (): Builder => GeoRegion::query())
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->description(fn (GeoRegion $record): ?string => $record->description),

                TextColumn::make('slug')
                    ->label('Script name')
                    ->fontFamily('mono')
                    ->searchable()
                    ->copyable()
                    ->tooltip('Use this in /api/regions/area/{name}/contains'),

                TextColumn::make('client_numbers')
                    ->label('Clients')
                    ->badge()
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('client_numbers', 'like', '%'.$search.'%')),

                TextColumn::make('country')
                    ->formatStateUsing(fn (string $state): string => GeoRegion::COUNTRIES[$state] ?? $state),

                TextColumn::make('min_precision')
                    ->label('Minimum match')
                    ->formatStateUsing(fn (GeoRegion $record): string => ucfirst($record->min_precision->value)),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),

                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->since()
                    ->sortable()
                    ->color('gray'),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Status')
                    ->placeholder('All')
                    ->trueLabel('Active')
                    ->falseLabel('Inactive'),
            ])
            ->headerActions([
                Action::make('create')
                    ->label('New Region')
                    ->visible($canManage)
                    ->url(route('system.regions.create')),
            ])
            ->recordActions([
                Action::make('test')
                    ->label('Test address')
                    ->link()
                    ->modalHeading(fn (GeoRegion $record): string => 'Test an address against '.$record->name)
                    ->modalDescription('Runs exactly what a script calling the API gets, including the Geocodio lookup.')
                    ->modalSubmitActionLabel('Test')
                    ->schema([
                        TextInput::make('address')
                            ->label('Address')
                            ->required()
                            ->maxLength(500),
                    ])
                    ->action(function (GeoRegion $record, array $data): void {
                        RegionsSectionAccess::authorize(Capability::RegionsView);
                        $this->notifyTest($record, (string) $data['address']);
                    }),

                Action::make('edit')
                    ->label('Edit')
                    ->link()
                    ->visible($canManage)
                    ->url(fn (GeoRegion $record): string => route('system.regions.edit', $record)),

                Action::make('toggleActive')
                    ->label(fn (GeoRegion $record): string => $record->is_active ? 'Deactivate' : 'Activate')
                    ->link()
                    ->visible($canManage)
                    ->requiresConfirmation(fn (GeoRegion $record): bool => $record->is_active)
                    ->modalDescription('Scripts asking about an inactive region get a 404 until it is activated again.')
                    ->action(function (GeoRegion $record): void {
                        $this->authorizeRegionsManage();

                        $record->update(['is_active' => ! $record->is_active, 'updated_by' => auth()->id()]);

                        Notification::make()
                            ->title($record->name.' '.($record->is_active ? 'activated' : 'deactivated').'.')
                            ->success()
                            ->send();
                    }),

                Action::make('delete')
                    ->label('Delete')
                    ->link()
                    ->color('danger')
                    ->visible($canManage)
                    ->requiresConfirmation()
                    ->modalHeading(fn (GeoRegion $record): string => 'Delete '.$record->name.'?')
                    ->modalDescription('Scripts that use this region will get a 404. Its script name becomes free for a new region.')
                    ->action(function (GeoRegion $record): void {
                        $this->authorizeRegionsManage();

                        $record->update(['updated_by' => auth()->id()]);
                        $record->delete();

                        Notification::make()->title('Region deleted.')->success()->send();
                    }),
            ]);
    }

    private function notifyTest(GeoRegion $region, string $address): void
    {
        try {
            $result = app(RegionChecker::class)->check($region, $address);
        } catch (AddressNotFoundException $e) {
            Notification::make()
                ->title('422 — address not usable')
                ->body($e->getMessage())
                ->warning()
                ->send();

            return;
        } catch (GeocoderUnavailableException $e) {
            Notification::make()
                ->title('503 — address lookup unavailable')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        } catch (InvalidGeometryException $e) {
            Notification::make()->title('This region\'s boundary is unusable')->body($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()
            ->title($result->inside ? 'Inside (1)' : 'Outside (0)')
            ->body(sprintf(
                '%s — %s match, %s m from the nearest edge.%s',
                $result->location->formattedAddress ?? $address,
                $result->location->precision->value,
                number_format($result->distanceToEdgeMeters),
                $result->location->cached ? ' (cached lookup)' : '',
            ))
            ->color($result->inside ? 'success' : 'gray')
            ->icon($result->inside ? 'heroicon-o-check-circle' : 'heroicon-o-x-circle')
            ->persistent()
            ->send();
    }

    public function render(): View
    {
        return view('livewire.system.regions.region-list');
    }
}
