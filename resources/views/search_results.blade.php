@extends('layouts.inventory_shell', [
    'namePage' => 'Search Result(s)',
    'activePage' => 'search_results',
])

@section('inventory_main')
<style>
	.search-result-thumb-wrap { overflow: hidden; }
	.search-price-updated {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		margin: 4px 0 2px;
		padding: 3px 10px;
		border-radius: 999px;
		background: #E8F1FC;
		color: #2563EB;
		font-size: 11px;
		font-weight: 500;
		line-height: 1.3;
		white-space: nowrap;
	}
	.search-price-updated i {
		font-size: 12px;
		color: #2563EB;
	}
	.lifecycle-status-tag-blade {
		max-width: calc(100% - 8px);
		display: inline-block;
		vertical-align: middle;
		margin-left: 8px;
		padding: 2px 6px;
		border-radius: 4px;
		color: #fff;
		font-weight: 700;
		font-size: 11px;
		line-height: 1.25;
		letter-spacing: 0.02em;
		white-space: nowrap;
		overflow: hidden;
		text-overflow: ellipsis;
		box-shadow: 0 1px 2px rgba(0, 0, 0, 0.2);
		pointer-events: none;
	}
</style>
<div class="content border-0 bg-transparent shadow-none p-0 m-0 w-100 min-width-0 search-results-page">
	<div class="content-header p-0 m-0">
		<div class="container-fluid">
			<div class="row">
				<div class="col-sm-12">
					<div class="row">
						<div class="col-12">
							<div class="container-fluid d-block d-xl-none">
								<div class="row mb-2">
									<div class="col-7">
										<p class="card-title mt-1 font-weight-bold" style="font-size: 8pt" data-search-summary>
											@if(request('searchString') && request('searchString') != '') 
												Search result(s) for "{{ request('searchString') }}"
											@else
												Item List
											@endif
										</p>
									</div>
									<div class="col-5 text-right">
										@if (array_filter(request()->all()))
											<p class="card-title mt-1 ml-4 font-weight-bold float-right" style="font-size: 8pt">
												<a href="/search_results">
													<i class="fa fa-refresh"></i>&nbsp;Clear Searches
												</a>
											</p>
										@endif
									</div>
								</div>
								<div class="row mb-2">
									<span class="text-muted" style="font-size: 8pt">
										@foreach ($breadcrumbs as $breadcrumb)
											{{ !$loop->first ? ' / ' : null }}<a href="{!! request()->fullUrlWithQuery(['group' => $breadcrumb]) !!}" class="text-muted" style="text-decoration: none !important; text-transform: none !important;"><span style="{{ $loop->last ? 'font-weight: 700; color: #212529' : null }}">{{ $breadcrumb }}</span></a>
										@endforeach
									</span>
								</div>
							</div>
							<div id="accordion" class="col-12 card card-gray card-outline m-0 p-0 search-results-card" style="max-height: 80vh">
								<div class="card m-0">
									{{-- Tabs + total on one row (aligned with + Advanced Filters / Item List) --}}
									<div class="d-flex flex-wrap align-items-end justify-content-between px-2 pt-2 border-bottom" style="border-color: #dee2e6;">
										<ul class="nav nav-tabs card-header-tabs border-0 m-0 flex-grow-1" role="tablist">
											<li class="nav-item">
												<a class="nav-link collapsed" data-toggle="collapse" data-target="#collapseOne" aria-controls="collapseOne" href="#collapseOne" style="font-size: 11pt;">
													<i class="fa fa-plus"></i>&nbsp;Advanced Filters
												</a>
											</li>
											<li class="nav-item">
												<span class="nav-link active mb-0" style="font-size: 11pt; cursor: default;">Item List</span>
											</li>
										</ul>
										<div class="d-flex align-items-center flex-shrink-0 pb-2 pl-2 ml-auto" id="search-results-tab-total">
											<span class="text-muted text-nowrap mr-1" style="font-size: 11pt;">Total result:</span>
											<span class="badge badge-info text-nowrap px-2 py-1" style="font-size: 11pt;" data-search-results-total>{{ number_format($totalItems) }}</span>
										</div>
									</div>
									<div class="row m-0 p-0 pt-2">
										<div class="col-12 col-xl-8">
											@php
												$promodiserRestriction = Auth::user()->user_group == 'Promodiser' ? 1 : 0;
											@endphp
											<button class="float-left btn text-left pt-0 d-block d-xl-none" data-toggle="modal" data-target="#mobile-filters-modal">
												<p class="card-title mt-2 ml-0" style="font-size: 10pt !important">
													<i class="fa fa-bars"></i>&nbsp;Filters
												</p>
											</button>

											<p class="card-title mt-2 ml-0 ml-xl-2 d-none d-xl-inline" style="font-size: 14px;" data-search-summary>
												@if(request('searchString') && request('searchString') != '') 
													Search result(s) for "{{ request('searchString') }}"
												@else
													Item List
												@endif
												&nbsp;
												<small class="text-muted">
													@foreach ($breadcrumbs as $breadcrumb)
														{{ !$loop->first ? ' / ' : null }}<a href="{!! request()->fullUrlWithQuery(['group' => $breadcrumb == $root ? null : $breadcrumb]) !!}" class="text-muted" style="text-decoration: none !important; text-transform: none !important;"><span style="{{ $loop->last ? 'font-weight: 700; color: #212529' : null }}">{{ $breadcrumb }}</span></a>
													@endforeach
												</small>
											</p>
											@if (array_filter(request()->all()))
												<p class="card-title mt-2 ml-4 d-none d-xl-inline" style="font-size: 14px;">
													<a href="/search_results">
														<i class="fa fa-refresh"></i>&nbsp;Clear Searches
													</a>
												</p>
											@endif

											<!-- Filters Modal -->
											<div class="modal left fade" id="mobile-filters-modal" tabindex="-1" role="dialog" aria-labelledby="myModalLabel">
												<div class="modal-dialog" role="document">
													<div class="modal-content">
														<div class="modal-body">
															<div class="text-right pb-2">
																<i class="fa fa-close" onclick="close_modal('#mobile-filters-modal')" style="cursor: pointer"></i>
															</div>
															<div class="tree container"><!-- Item Group -->
																<ul style="padding-left: 0 !important">
																	@foreach (array_keys($itemGroups) as $item)
																		@php
																			$lvl2 = isset($itemGroupArray[$item]['lvl2']) ? $itemGroupArray[$item]['lvl2'] : [];
																		@endphp
																		<li>
																			<span class="w-100 {{ !$lvl2 ? 'p-2' : 'p-0' }}" style="border: none !important">
																				<a style="color: #000; font-size: 10pt;" href="{!! $lvl2 ? request()->fullUrlWithQuery(['group' => $item]) : request()->fullUrlWithQuery(['searchString' => null, 'group' => $item, 'wh' => null, 'classification' => null]) !!}">
																					<div class="btn-group w-100" role="group" aria-label="Basic example">
																						<button type="button" class="btn w-25" style="background-color: #001F3F; color: #fff"><i class="far {{ $lvl2 ? 'fa-folder-open' : 'fa-file' }}"></i></button>
																						<button type="button" class="btn w-75" style="border: 2px solid #001F3F">{{ $item }}</button>
																					</div>
																				</a>
																			</span>
																			@if ($lvl2)
																				@include('search_results_item_group_tree', ['all' => $all, 'groups' => $lvl2, 'current_lvl' => 2, 'prev_obj' => $item])
																			@endif
																		</li>
																	@endforeach
																</ul>
															</div>
														</div>

													</div><!-- modal-content -->
												</div><!-- modal-dialog -->
											</div><!-- modal -->
										</div>
									</div>
									
									<div id="collapseOne" class="collapse border border-outline-secondary collapse" aria-labelledby="headingOne" data-parent="#accordion">
										<div class="card-body p-0">
											<div class="col-12 mx-auto">
												<div class="row pt-2">
													<div class="col-12 col-md-1 col-xl-2 mx-auto general-filter-label text-left text-md-right" style="font-size: 10pt; white-space: nowrap">
														<label class="font-responsive">Search For:</label>
													</div>
													<div class="col-12 col-md-2 col-xl-2 mx-auto pb-2 pb-xl-0">
														<div class="form-group text-left m-0 w-100 mx-auto" id="item-class-filter-parent" style="font-size: 10pt;">
															<select id="item-class-filter" class="btn btn-default"></select>
														</div>
													</div>
													<div class="col-12 col-md-{{ $promodiserRestriction ? 2 : 3 }} col-xl-2 mx-auto pb-2 pb-xl-0">
														<div class="form-group text-left m-0 w-100 mx-auto" id="warehouse-filter-parent" style="font-size: 10pt;">
															<select name="warehouse" id="warehouse-filter" class="form-control"></select>
														</div>
													</div>
													<div class="col-12 col-md-{{ $promodiserRestriction ? 2 : 3 }} col-xl-2 mx-auto">
														<div class="form-group text-left m-0 w-100 mx-auto pb-2 pb-xl-0" id="brand-filter-parent" style="font-size: 10pt;">
															<select name="brand" id="brand-filter" class="form-control"></select>
														</div>
													</div>
													@if (!$promodiserRestriction)
													<div class="col-12 col-md-2 col-xl-{{ $promodiserRestriction ? 2 : 4 }} mx-auto checkbox-container">
														<div class="row">
															<div class="form-group m-0r col-12 m-0">
																@php
																	$checkQty = 1;
																	if(request('check_qty')){
																		$checkQty = request('check_qty') == 'on' ? 1 : 0;
																	}
																@endphp
																<label style="white-space: nowrap">
																	<input type="checkbox" class="minimal cb-2" id="cb-2" {{ $checkQty == 1 ? 'checked' : null }} >
																	
																	<span style="font-size: 12px;">Hide out of stock</span>
																</label>
															</div>
														</div>
													</div>
													@endif
													@if ($promodiserRestriction)
														<div class="col-6 col-md-3 col-xl-2 mx-auto text-center">
															<div class="form-group m-0r">
																<label style="white-space: nowrap">
																	<input type="checkbox" class="minimal" id="promodiser-warehouse" {{ (request('assigned_to_me')) ? 'checked' : null }} >
																	
																	<span class="filter-font">Warehouse Assigned to Me</span>
																</label>
															</div>
														</div>
														<div class="col-6 col-md-3 col-xl-2 mx-auto text-center">
															<div class="form-group m-0r">
																<label style="white-space: nowrap">
																	<input type="checkbox" class="minimal" id="promodiser-items" {{ (request('assigned_items')) ? 'checked' : null }} >
																	
																	<span class="filter-font">Items in my Branch</span>
																</label>
															</div>
														</div>
													@endif
												</div>
											</div>
										</div>
									</div>
									<div class="row flex-xl-nowrap">
										<div class="col-12 col-xl-2 d-none {{ $itemGroups ? 'd-xl-block' : null }} order-1" style="max-height: 85vh">
											<div class="card mb-3 pt-0" style="max-height: 100% !important; overflow-y: auto">
												{{-- "Finished Filters" blue bar per design --}}
												<div class="search-results-finished-filters-bar px-2 py-2 d-flex align-items-center justify-content-between">
													<span class="text-white font-weight-bold" style="font-size: 11pt;"><i class="fa fa-check mr-1"></i>Finished Filters</span>
													<i class="fa fa-chevron-down text-white" style="font-size: 10pt;"></i>
												</div>
												<div class="tab-content" style="min-height: 100% !important">
													<div class="tree container"><!-- Item Group -->
														<ul style="padding-left: 0 !important" >
															@foreach (array_keys($itemGroups) as $item)
																@php
																	$lvl2 = isset($itemGroupArray[$item]['lvl2']) ? $itemGroupArray[$item]['lvl2'] : [];
																@endphp
																<li class="{{ !$lvl2 ? 'p-2' : 'p-0' }}">
																	<span class="p-0 w-75 tree-item" style="border: none !important">
																		<a style="color: inherit; font-size: 10pt;" href="{!! request()->fullUrlWithQuery(['group' => $item]) !!}">
																			<div class="btn-group w-100" role="group" aria-label="Basic example">
																				<button type="button" class="btn w-25 p-0" style="background-color: #001F3F; color: #fff"><i class="far {{ $lvl2 ? 'fa-folder-open' : 'fa-file' }}"></i></button>
																				<button type="button" class="btn w-75 p-0" style="border: 2px solid #001F3F; font-size: 10pt; color: inherit">{{ $item }}</button>
																			</div>
																		</a>
																	</span>
																	@if ($lvl2)
																		@include('search_results_item_group_tree', ['all' => $all, 'groups' => $lvl2, 'current_lvl' => 2, 'prev_obj' => $item])
																	@endif
																</li>
															@endforeach
														</ul>
													</div>
												</div>
											</div>
										</div>
										{{-- <div class="col-2 d-none {{ $itemGroups ? 'd-xl-block' : null }}">
											<div class="card mb-3 pt-0">
												@php
													$category = collect(array_keys($itemGroups))->chunk(3);
												@endphp
												<div class="tab-content">
													@for($i = 0; $i < count($category); $i++)
														<div id="class-category-{{ $i + 1 }}" class="container tab-pane {{ $i == 0 ? 'active' : null }}" style="padding: 8px 0 0 0;">
															<div class="tree container"><!-- Item Group -->
																<ul style="padding-left: 0 !important" >
																	@foreach ($category[$i] as $item)
																		@php
																			$lvl2 = isset($itemGroupArray[$item]['lvl2']) ? $itemGroupArray[$item]['lvl2'] : [];
																		@endphp
																		<li class="{{ !$lvl2 ? 'p-2' : 'p-0' }}">
																			<span class="p-0 w-75 tree-item" style="border: none !important">
																				<a style="color: inherit; font-size: 10pt;" href="{!! request()->fullUrlWithQuery(['group' => $item]) !!}">
																					<div class="btn-group w-100" role="group" aria-label="Basic example">
																						<button type="button" class="btn w-25 p-0" style="background-color: #001F3F; color: #fff"><i class="far {{ $lvl2 ? 'fa-folder-open' : 'fa-file' }}"></i></button>
																						<button type="button" class="btn w-75 p-0" style="border: 2px solid #001F3F; font-size: 10pt; color: inherit">{{ $item }}</button>
																					</div>
																				</a>
																			</span>
																			@if ($lvl2)
																				@include('search_results_item_group_tree', ['all' => $all, 'groups' => $lvl2, 'current_lvl' => 2, 'prev_obj' => $item])
																			@endif
																		</li>
																	@endforeach
																</ul>
															</div>
														</div>
													@endfor
												</div>
											</div>
										</div> --}}
										<div class="col-12 col-xl-{{ $itemGroups ? '10' : '12' }} order-2">
										<div id="search-results-app" data-no-img-url="{{ $noImgPlaceholder }}">
										<div id="search-results-list">
										<div class="col-12">
											<div class="container-fluid m-0">
												@php
													$lifecycleColors = config('lifecycle_status.colors', []);
													$lifecycleUnknown = config('lifecycle_status.unknown_color', '#6B7280');
												@endphp
												@forelse ($itemList as $row)
													@php
														$lifecycleLabel = isset($row['lifecycleStatus']) && $row['lifecycleStatus'] !== '' ? trim((string) $row['lifecycleStatus']) : null;
														$lifecycleBg = $lifecycleLabel ? ($lifecycleColors[$lifecycleLabel] ?? $lifecycleUnknown) : null;
													@endphp
													<div class="mb-1"></div>
													<div class="d-none d-xl-block border border-outline-secondary search-result-row-card"><!-- Desktop -->
														<div class="row m-0 align-items-start">
															<div class="col-12 col-sm-4 col-md-3 col-lg-2 p-1 text-center text-md-left">
																<div class="search-result-thumb-wrap position-relative mx-auto mx-md-0" style="max-width: 140px">
																	<a href="{{ $row['image'] }}" data-item-code="{{ $row['name'] }}" class="view-images d-block">
																		<img src="{{ $row['image'] }}" class="img w-100" alt="" onerror="if(this.dataset.fallbackApplied){return;} this.dataset.fallbackApplied='1'; this.src='{{ $noImgPlaceholder }}';">
																	</a>
																</div>
					
																<div class="text-center mt-2 mb-1">
																	<div class="item-action-row">
																		<a href="/get_item_details/{{ $row['name'] }}" class="item-action-link">
																			<div class="btn btn-primary btn-xs btn-block item-action-btn">
																				<i class="fa fa-search"></i> <span class="d-inline d-md-none" style="font-size: 10pt">View Item Details</span>
																			</div>
																		</a>
																		<a href="#" class="cLink d-none d-xl-inline item-action-link" value="Print Barcode" onClick="javascript:void window.open('/print_barcode/{{ $row['name'] }}','1445905018294','width=450,height=700,toolbar=0,menubar=0,location=0,status=1,scrollbars=1,resizable=1,left=0,top=0');return false;">
																			<div class="btn btn-warning btn-xs btn-block item-action-btn">
																				<i class="fa fa-qrcode"></i>
																			</div>
																		</a>
																	</div>
																</div>
															</div>
															<div class="col-12 col-sm-8 col-md-6 col-lg-5 p-1 min-width-0">
																<div class="col-md-12 m-0 text-left search-result-detail-col" >
																	<span class="font-italic item-class">
																		{{ $row['item_classification'] }} - {!! $row['item_group'] !!}
																		@if ($lifecycleLabel)
																			<span class="lifecycle-status-tag-blade" style="background-color: {{ $lifecycleBg }};">{{ $lifecycleLabel }}</span>
																		@endif
																	</span>
																	@if (in_array($row['name'], $bundledItems))
																		&nbsp;<span class="badge badge-info font-italic" style="font-size: 8pt;">Product Bundle&nbsp;</span>
																	@endif
																	<br/>
																	<span class="text-justify item-name" style="font-size: 10pt !important;"><b>{{ $row['name'] }}</b> - {!! $row['description'] !!}</span>
																	@if ($row['package_dimension'])
																		<dl class="mt-3 mb-0">
																			<dt style="font-size: 9pt;" class="text-muted ">Package Dimension</dt>
																			<dd style="font-size: 8pt;" class="text-muted text-justify pt-1">
																				{!! $row['package_dimension'] !!}
																			</dd>
																		</dl>
																	@else
																		<br>
																	@endif
																	@if ($row['part_nos'])
																		<span class="text-justify item-name"><b>Part No(s)</b> {{ $row['part_nos'] }} </span>
																	@endif
																	@if (in_array($userDepartment, $allowedDepartment) && !in_array(Auth::user()->user_group, ['Manager', 'Director']) && $row['default_price'] > 0)
																	<p class="mt-3 mb-2">
																		<span class="d-block font-weight-bold" style="font-size: 15pt;">{{ '₱ ' . number_format($row['default_price'], 2, '.', ',') }}</span>
																		@if (!empty($row['price_updated_at']))
																			<span class="d-block"><span class="search-price-updated"><i class="far fa-clock" aria-hidden="true"></i> Last Updated at: {{ $row['price_updated_at'] }}</span></span>
																		@endif
																		<span class="d-block" style="font-size: 9pt;">Standard Selling Price</span>
																	</p>
																	@endif
																	@if(in_array(Auth::user()->user_group, ['Manager', 'Director']) && $row['default_price'] > 0)
																	<p class="mt-3 mb-2">
																		<span class="d-block font-weight-bold" style="font-size: 15pt;">{{ '₱ ' . number_format($row['default_price'], 2, '.', ',') }}</span>
																		@if (!empty($row['price_updated_at']))
																			<span class="d-block"><span class="search-price-updated"><i class="far fa-clock" aria-hidden="true"></i> Last Updated at: {{ $row['price_updated_at'] }}</span></span>
																		@endif
																		<span class="d-block" style="font-size: 9pt;">Standard Selling Price</span>
																	</p>
																	@endif
																</div>
															</div>
															<div class="col-12 col-md-3 col-lg-5 p-1 min-width-0">
																@if ($row['item_inventory'])
																	<table class="table table-sm table-bordered warehouse-table table-hover">
																		<thead>
																			<tr>
																				<th class="text-center wh-cell">Warehouse</th>
																				<th class="text-center qtr-cell text-muted">Reserved Qty</th>
																				<th class="text-center qtr-cell">Available Qty</th>
																			</tr>
																		</thead>
																		@foreach($row['item_inventory'] as $inv)
																			<tr>
																				<td class="text-center" >
																					{{ $inv['warehouse'] }}
																					@if ($inv['location'])
																						<small class="text-muted font-italic"> - {{ $inv['location'] }}</small>
																					@endif
																				</td>
																				<td class="text-center">
																					@include('partials.qty_cell', ['qty' => $inv['reserved_qty'] ?? null, 'uom' => $inv['stock_uom'], 'style' => 'muted', 'dashWhenZero' => true])
																				</td>
																				<td class="text-center">
																					@include('partials.qty_cell', [
																						'qty' => $inv['available_qty'] ?? null,
																						'uom' => $inv['stock_uom'],
																						'reorderLevel' => $inv['warehouse_reorder_level'] ?? 0,
																						'style' => 'badge',
																						'badgeMode' => 'reorder',
																						'badgeFontSize' => '14px',
																						'dashWhenZero' => true,
																					])
																				</td>
																			</tr>
																		@endforeach
																	</table>
																@elseif(!in_array($row['name'], $bundledItems))
																	<div class="h-75 d-flex align-items-center">
																		<p class="pt-2 mx-auto">No Available Stock on All Warehouses</p>
																	</div>
																@endif
																<div class="col-md-12"><!-- View Consignment Warehouse (Desktop View) -->
																	@if(Auth::user() && Auth::user()->user_group != 'Promodiser' and count($row['consignment_warehouses']) > 0)
																	<div class="text-center">
																		<a href="#" class="btn btn-primary uppercase p-1" data-toggle="modal" data-target="#vcw{{ $row['name'] }}" style="font-size: 11px;">View Consignment Warehouse</a>
																	</div>
						
																	<div class="modal fade" id="vcw{{ $row['name'] }}" tabindex="-1" role="dialog">
																		<div class="modal-dialog modal-xl" role="document">
																			<div class="modal-content">
																				<div class="modal-header">
																					<h5 class="modal-title consignment-head">{{ $row['name'] }} - Consignment Warehouse(s)</h5>
																					<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
																				</div>
																				<form></form>
																				<div class="modal-body">
																					<table class="table table-hover m-0" style="font-size: 10pt;">
																						<col style="width: 75%;">
																						<col style="width: 12%;">
																						<col style="width: 12%;">
																						<tr>
																							<th class="consignment-th p-2 text-center">Warehouse</th>
																							<th class="consignment-th p-2 text-center text-muted" style="font-size: 9pt;">Available Qty<br/>({{ collect($row['consignment_warehouses'])->sum('actual_qty') }})</th>
																							<th class="consignment-th p-2 text-center">In Store<br/>({{ collect($row['consignment_warehouses'])->sum('consigned_qty') }})</th>
																						</tr>
																						@forelse($row['consignment_warehouses'] as $con)
																							@if ($con['actual_qty'] <= 0 && $con['consigned_qty'] <= 0)
																								@continue
																							@endif
																							@php
																								$maxActualQty = collect($row['consignment_warehouses'])->max('actual_qty');
																								$maxConsignedQty = collect($row['consignment_warehouses'])->max('consigned_qty');
																							@endphp
																							@if (($maxActualQty * 1) > 0 || ($maxConsignedQty * 1) > 0)
																								<tr>
																									<td class="consignment-name p-2">
																										{{ $con['warehouse'] }}
																										@if ($con['location'])
																											<small class="text-muted font-italic">- {{ $con['location'] }}</small>
																										@endif
																									</td>
																									<td class="text-center p-2">
																										@include('partials.qty_cell', ['qty' => $con['actual_qty'] ?? null, 'uom' => $con['stock_uom'], 'style' => 'muted', 'dashWhenZero' => true])
																									</td>
																									<td class="text-center p-2">
																										@include('partials.qty_cell', [
																											'qty' => $con['consigned_qty'] ?? null,
																											'uom' => $con['stock_uom'],
																											'style' => 'badge',
																											'badgeMode' => 'binary',
																											'badgeFontSize' => '10pt',
																											'dashWhenZero' => true,
																										])
																									</td>
																								</tr>
																							@else
																								<tr>
																									<td class="text-center font-italic" colspan="3">NO STOCKS AVAILABLE</td>
																								</tr>
																							@endif
																						@empty
																						<tr>
																							<td class="text-center font-italic" colspan="3">NO WAREHOUSE ASSIGNED</td>
																						</tr>
																						@endforelse
																					</table>
																				</div>
																				<div class="modal-footer">
																					<button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
																				</div>
																			</div>
																		</div>
																	</div>
																	@endif
																</div><!-- View Consignment Warehouse -->
															</div>
														</div>
													</div>
													<div class="d-block d-xl-none border border-outline-secondary search-result-row-card"><!-- Mobile/Tablet -->
														<div class="search-result-layout">
															<div class="search-result-media p-1">
																<div class="search-result-thumb-wrap position-relative">
																	<a href="{{ $row['image'] }}" data-item-code="{{ $row['name'] }}" class="view-images d-block">
																		<img src="{{ $row['image'] }}" class="img w-100" alt="" onerror="if(this.dataset.fallbackApplied){return;} this.dataset.fallbackApplied='1'; this.src='{{ $noImgPlaceholder }}';">
																	</a>
																</div>

																<a href="/get_item_details/{{ $row['name'] }}">
																	<div class="btn btn-sm btn-primary w-100">
																		<i class="fa fa-search font-responsive"></i> <span class="d-inline font-responsive">View</span>
																	</div>
																</a>
															</div>
															<div class="search-result-identity p-1 min-width-0">
																<span class="font-italic item-class">
																	{{ $row['item_classification'] }} - {!! $row['item_group'] !!}
																	@if ($lifecycleLabel)
																		<span class="lifecycle-status-tag-blade" style="background-color: {{ $lifecycleBg }};">{{ $lifecycleLabel }}</span>
																	@endif
																</span>
																@if (in_array($row['name'], $bundledItems))
																	&nbsp;<span class="badge badge-info font-italic d-none d-md-inline p-0" style="font-size: 8pt;">&nbsp;Product Bundle&nbsp;</span>
																@endif
																<div class="item-name search-result-code">
																	@if (in_array($row['name'], $bundledItems))
																		<i class="fas fa-box-open text-info d-md-none"></i>
																	@endif
																	<span style="font-weight: 900 !important">{{ $row['name'] }}</span>
																</div>
															</div>
															<div class="search-result-details p-1 min-width-0">
																<span class="text-justify item-name">{!! $row['description'] !!}</span>
																@if ($row['package_dimension'])
																	<dl class="mt-3 mb-0">
																		<dt style="font-size: 9pt;">Package Dimension</dt>
																		<dd style="font-size: 8pt;" class="text-justify pt-1">
																			{!! $row['package_dimension'] !!}
																		</dd>
																	</dl>
																@else
																	<br>
																@endif
																@if ($row['part_nos'])
																	<span class="text-justify item-name"><b>Part No(s)</b> {{ $row['part_nos'] }} </span>
																@endif
																@if (in_array($userDepartment, $allowedDepartment) && !in_array(Auth::user()->user_group, ['Manager', 'Director']) && $row['default_price'] > 0) 
																<p class="mt-3 mb-2">
																	<span class="d-block font-weight-bold" style="font-size: 15pt;">{{ '₱ ' . number_format($row['default_price'], 2, '.', ',') }}</span>
																	@if (!empty($row['price_updated_at']))
																		<span class="d-block"><span class="search-price-updated"><i class="far fa-clock" aria-hidden="true"></i> Last Updated at: {{ $row['price_updated_at'] }}</span></span>
																	@endif
																	<span class="d-block" style="font-size: 9pt;">Standard Selling Price</span>
																</p>
																@endif
																@if(in_array(Auth::user()->user_group, ['Manager', 'Director']) && $row['default_price'] > 0)
																<p class="mt-3 mb-2">
																	<span class="d-block font-weight-bold" style="font-size: 15pt;">{{ '₱ ' . number_format($row['default_price'], 2, '.', ',') }}</span>
																	@if (!empty($row['price_updated_at']))
																		<span class="d-block"><span class="search-price-updated"><i class="far fa-clock" aria-hidden="true"></i> Last Updated at: {{ $row['price_updated_at'] }}</span></span>
																	@endif
																	<span class="d-block" style="font-size: 9pt;">Standard Selling Price</span>
																</p>
																@endif
															</div>
															<div class="search-result-stock p-1 min-width-0">
																<div class="search-result-stock-scroll">
																<div class="d-none d-md-block">
																	@if ($row['item_inventory'])
																		<table class="table table-sm table-bordered warehouse-table table-striped">
																			<thead>
																				<tr>
																					<th class="text-center wh-cell">Warehouse</th>
																					<th class="text-center qtr-cell text-muted">Reserved Qty</th>
																					<th class="text-center qtr-cell">Available Qty</th>
																				</tr>
																			</thead>
																			@foreach($row['item_inventory'] as $inv)
																				<tr>
																					<td class="text-center" >
																						{{ $inv['warehouse'] }}
																						@if ($inv['location'])
																							<small class="text-muted font-italic"> - {{ $inv['location'] }}</small>
																						@endif
																					</td>
																					<td class="text-center">
																						@include('partials.qty_cell', ['qty' => $inv['reserved_qty'] ?? null, 'uom' => $inv['stock_uom'], 'style' => 'muted', 'dashWhenZero' => true])
																					</td>
																					<td class="text-center">
																						@include('partials.qty_cell', [
																							'qty' => $inv['available_qty'] ?? null,
																							'uom' => $inv['stock_uom'],
																							'reorderLevel' => $inv['warehouse_reorder_level'] ?? 0,
																							'style' => 'badge',
																							'badgeMode' => 'reorder',
																							'badgeFontSize' => '14px',
																							'dashWhenZero' => true,
																						])
																					</td>
																				</tr>
																			@endforeach
																		</table>
																	@elseif(!in_array($row['name'], $bundledItems))
																		<div class="h-100 d-flex align-items-center">
																			<p class="pt-2 mx-auto">No Available Stock on All Warehouses</p>
																		</div>
																	@endif
																	
																	<div class="container-fluid mb-2"><!-- View Consignment Warehouse(Tablet View) -->
																		@if(Auth::user() && Auth::user()->user_group != 'Promodiser' and count($row['consignment_warehouses']) > 0)
																		<div class="text-center">
																			<a href="#" class="btn btn-primary uppercase p-1" data-toggle="modal" data-target="#tablet-vcw{{ $row['name'] }}" style="font-size: 11px;">View Consignment Warehouse</a>
																		</div>
							
																		<div class="modal fade" id="tablet-vcw{{ $row['name'] }}" tabindex="-1" role="dialog">
																			<div class="modal-dialog modal-xl" role="document">
																				<div class="modal-content">
																					<div class="modal-header">
																						<h5 class="modal-title consignment-head">{{ $row['name'] }} - Consignment Warehouse(s) </h5>
																						<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
																					</div>
																					<form></form>
																					<div class="modal-body">
																						<table class="table table-hover m-0" style="font-size: 10pt;">
																							<col style="width: 75%;">
																							<col style="width: 12%;">
																							<col style="width: 12%;">
																							<tr>
																								<th class="consignment-th p-2 text-center">Warehouse</th>
																								<th class="consignment-th p-2 text-center text-muted" style="font-size: 9pt;">Available Qty ({{ collect($row['consignment_warehouses'])->sum('actual_qty') }})</th>
																								<th class="consignment-th p-2 text-center">In Store<br/>({{ collect($row['consignment_warehouses'])->sum('consigned_qty') }})</th>
																							</tr>
																							@forelse($row['consignment_warehouses'] as $con)
																								@if ($con['actual_qty'] <= 0 && $con['consigned_qty'] <= 0)
																									@continue
																								@endif
																								@php
																									$maxActualQty = collect($row['consignment_warehouses'])->max('actual_qty');
																									$maxConsignedQty = collect($row['consignment_warehouses'])->max('consigned_qty');
																								@endphp
																								@if (($maxActualQty * 1) > 0 || ($maxConsignedQty * 1) > 0)
																									<tr>
																										<td class="consignment-name p-2">
																											{{ $con['warehouse'] }}
																											@if ($con['location'])
																												<small class="text-muted font-italic">- {{ $con['location'] }}</small>
																											@endif
																										</td>
																										<td class="text-center p-2">
																											@include('partials.qty_cell', ['qty' => $con['actual_qty'] ?? null, 'uom' => $con['stock_uom'], 'style' => 'muted', 'dashWhenZero' => true])
																										</td>
																										<td class="text-center p-2">
																											@include('partials.qty_cell', [
																												'qty' => $con['consigned_qty'] ?? null,
																												'uom' => $con['stock_uom'],
																												'style' => 'badge',
																												'badgeMode' => 'binary',
																												'badgeFontSize' => '10pt',
																												'dashWhenZero' => true,
																											])
																										</td>
																									</tr>
																								@else
																									<tr>
																										<td class="text-center font-italic" colspan="3">NO STOCKS AVAILABLE</td>
																									</tr>
																								@endif
																							@empty
																							<tr>
																								<td class="text-center font-italic" colspan="3">NO WAREHOUSE ASSIGNED</td>
																							</tr>
																							@endforelse
																						</table>
																					</div>
																					<div class="modal-footer">
																						<button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
																					</div>
																				</div>
																			</div>
																		</div>
																		@endif
																	</div><!-- View Consignment Warehouse -->
																</div>
																</div>
														<div class="d-md-none">
															<div class="container-fluid mb-1">
																@if ($row['item_inventory'])
																	<table class="table table-sm table-bordered warehouse-table table-striped m-0 p-0">
																		<thead>
																			<tr>
																				<th class="text-center wh-cell">Warehouse</th>
																				<th class="text-center qtr-cell text-muted">Reserved Qty</th>
																				<th class="text-center qtr-cell">Available Qty</th>
																			</tr>
																		</thead>
																		@foreach($row['item_inventory'] as $inv)
																			<tr>
																				<td class="text-center" >
																					{{ $inv['warehouse'] }}
																					@if ($inv['location'])
																						<small class="text-muted font-italic"> - {{ $inv['location'] }}</small>
																					@endif
																				</td>
																				<td class="text-center">
																					@include('partials.qty_cell', ['qty' => $inv['reserved_qty'] ?? null, 'uom' => $inv['stock_uom'], 'style' => 'muted', 'dashWhenZero' => true])
																				</td>
																				<td class="text-center">
																					@include('partials.qty_cell', [
																						'qty' => $inv['available_qty'] ?? null,
																						'uom' => $inv['stock_uom'],
																						'reorderLevel' => $inv['warehouse_reorder_level'] ?? 0,
																						'style' => 'badge',
																						'badgeMode' => 'reorder',
																						'badgeFontSize' => '14px',
																						'dashWhenZero' => true,
																					])
																				</td>
																			</tr>
																		@endforeach
																	</table>
																@elseif(!in_array($row['name'], $bundledItems))
																	<p class="text-center pt-2 font-responsive">No Available Stock on All Warehouses</p>
																@endif
																
																<div class="container-fluid"><!-- View Consignment Warehouse(Mobile View) -->
																	@if(Auth::user() && Auth::user()->user_group != 'Promodiser' and count($row['consignment_warehouses']) > 0)
																	<div class="text-center">
																		<a href="#" class="btn btn-primary uppercase p-1" data-toggle="modal" data-target="#mobile-vcw{{ $row['name'] }}" style="font-size: 11px;">View Consignment Warehouse</a>
																	</div>
						
																	<div class="modal fade" id="mobile-vcw{{ $row['name'] }}" tabindex="-1" role="dialog">
																		<div class="modal-dialog modal-xl" role="document">
																			<div class="modal-content">
																				<div class="modal-header">
																					<h4 class="modal-title consignment-head">{{ $row['name'] }} - Consignment Warehouse(s) </h4>
																					<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
																				</div>
																				<form></form>
																				<div class="modal-body">
																					<table class="table table-hover m-0" style="font-size: 9pt;">
																						<col style="width: 60%;">
																						<col style="width: 15%;">
																						<col style="width: 25%;">
																						<tr>
																							<th class="consignment-th p-2 text-center">Warehouse</th>
																							<th class="consignment-th p-2 text-center text-muted" style="font-size: 9pt;">Available ({{ collect($row['consignment_warehouses'])->sum('actual_qty') }})</th>
																							<th class="consignment-th p-2 text-center">In Store<br/>({{ collect($row['consignment_warehouses'])->sum('actual_qty') }})</th>
																						</tr>
																						@forelse($row['consignment_warehouses'] as $con)
																							@if ($con['actual_qty'] <= 0 && $con['consigned_qty'] <= 0)
																								@continue
																							@endif
																							@php
																								$maxActualQty = collect($row['consignment_warehouses'])->max('actual_qty');
																								$maxConsignedQty = collect($row['consignment_warehouses'])->max('consigned_qty');
																							@endphp
																							@if (($maxActualQty * 1) > 0 || ($maxConsignedQty * 1) > 0)
																								<tr>
																									<td class="consignment-name p-2">
																										{{ $con['warehouse'] }}
																										@if ($con['location'])
																											<small class="text-muted font-italic">- {{ $con['location'] }}</small>
																										@endif
																									</td>
																									<td class="text-center p-2">
																										@include('partials.qty_cell', ['qty' => $con['actual_qty'] ?? null, 'uom' => $con['stock_uom'], 'style' => 'muted', 'dashWhenZero' => true])
																									</td>
																									<td class="text-center p-2">
																										@include('partials.qty_cell', [
																											'qty' => $con['consigned_qty'] ?? null,
																											'uom' => $con['stock_uom'],
																											'style' => 'badge',
																											'badgeMode' => 'binary',
																											'badgeFontSize' => '10pt',
																											'dashWhenZero' => true,
																										])
																									</td>
																								</tr>
																							@else
																								<tr>
																									<td class="text-center font-italic" colspan="3">NO STOCKS AVAILABLE</td>
																								</tr>
																							@endif
																						@empty
																						<tr>
																							<td class="text-center font-italic" colspan="3">NO WAREHOUSE ASSIGNED</td>
																						</tr>
																						@endforelse
																					</table>
																				</div>
																				<div class="modal-footer">
																					<button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
																				</div>
																			</div>
																		</div>
																	</div>
																	@endif
																</div><!-- View Consignment Warehouse -->
															</div>
														</div>
															</div>
														</div>
													</div>
												@empty
													<div class="col-md-12 text-center" style="padding: 25px;">
														<h5>No result(s) found / Stocks not available</h5>
													</div>
												@endforelse
											</div><!-- new table -->
				
											<div id="search-results-pagination" class="mt-3 ml-3 clearfix pagination" style="display: block;">
												<div class="container-fluid d-flex justify-content-end align-items-center">
													{{ $items->links() }}
												</div>
											</div>
										</div>
										</div><!-- #search-results-list -->
										</div><!-- #search-results-app -->
										</div><!-- .col-12.col-xl-10 results column -->
										<script>window.__SEARCH_RESULTS_INITIAL_HTML__ = document.getElementById('search-results-list') && document.getElementById('search-results-list').innerHTML;</script>
									</div>
									
								</div><!-- Card End -->
							</div>
						</div>
					</div>

				</div>
			</div>
		</div>
	</div>
</div>

<style>
	.search-results-card {
		border-radius: 14px !important;
		border: 1px solid rgba(13, 58, 110, 0.1) !important;
		box-shadow: 0 4px 24px rgba(0, 0, 0, 0.06);
	}
	.search-results-finished-filters-bar {
		background: #001F3F;
		border-radius: 4px 4px 0 0;
	}
	@media (min-width: 1200px) {
		.row.flex-xl-nowrap {
			flex-wrap: nowrap;
		}
		.row.flex-xl-nowrap .col-xl-10 {
			min-width: 0;
		}
	}
	.search-results-card .card-header,
	.search-results-card .card-body {
		border-radius: 0;
	}
	/* Avoid overflow-x: hidden on html/body so wide tables can scroll; contain only the search page content */
	.content.p-0.m-0,
	.search-results-page.content {
		overflow-x: clip;
		position: relative;
		min-width: 0;
		width: 100%;
	}
	.search-results-page .row.flex-xl-nowrap > .col-xl-2,
	.search-results-page .row.flex-xl-nowrap > .col-xl-10 {
		min-width: 0;
	}
	.itemClassContainer{
		min-height: 1px;
		/* overflow: auto; */
		white-space: nowrap;
		z-index: -9999;
	}
	.itemClassBubble{
		color: #000;
		text-decoration: none !important;
		text-transform: none !important;
		transition: .4s;
		padding: 1px;
		background-color: rgba(255,255,255, 0);
		border: none;
	}

	.responsive-item-code{
		font-size: 12pt
	}
	.responsive-description{
		font-size: 10pt
	}
	.category-btn-grp{
		transition: .4s;
	}

	.category-btn-grp:hover{
		box-shadow: 8px 1px 11px #001F3F;
	}

	.cLink{
		text-decoration: none !important;
		text-transform: none !important;
	}
	.item-action-row{
		display: flex;
		align-items: center;
		justify-content: center;
		gap: 6px;
	}
	.item-action-link{
		flex: 0 0 auto;
	}
	.item-action-btn{
		display: flex;
		align-items: center;
		justify-content: center;
		width: 56px;
		min-width: 56px;
		height: 30px;
		padding: 0;
		line-height: 1;
	}

	.tbl-custom-hover:hover,
		th.hover,
		td.hover,
		tr.hoverable:hover {
			background-color: #DCDCDC;
		}

		.nohover:hover {
		background-color: #fff;
		}
	
	.search-img{
		width: 100%;
		max-width: 100%;
	}
	.search-thumbnail{
		max-width: 200px;
		width: 100%;
	}
	.item-class{
		font-size: 12px;
	}
	.item-name, .warehouse-table{
		font-size: 13px;
	}
	.search-results-page .item-name {
		display: block;
		white-space: normal;
		word-break: normal;
		overflow-wrap: break-word;
	}
	.wh-cell{
		width: 50%;
	}
	.qty-cell{
		width: 25%;
	}
	.pagination{
		font-size: 15px;
	}
	.category-abbr-btn{
		background-color: #001F3F;
		color: #fff;
		border-radius: 5px 0 0 5px;
		font-size: 20px;
	}
	.category-name-btn{
		background-color: #fff;
		border-radius: 0 5px 5px 0
	}
	.stock-ledger-table-font{
		font-size: 11pt;
	}
	.category-btn{
		transition: .4s;
	}
	.category-btn:hover{
		box-shadow: #001F3F 2px 2px 8px;
	}
	.custom-border{
		box-shadow: 8px 1px 10px #001F3F;
	}

	.modal.left .modal-dialog{
		position: fixed;
		margin: auto;
		width: min(320px, 92vw) !important;
		max-width: 320px;
		height: 100%;
		-webkit-transform: translate3d(0%, 0, 0);
		    -ms-transform: translate3d(0%, 0, 0);
		     -o-transform: translate3d(0%, 0, 0);
		        transform: translate3d(0%, 0, 0);
	}

	.modal.left .modal-content{
		height: 100%;
		overflow-y: auto;
	}
	
	.modal.left .modal-body{
		padding: 15px 15px 80px;
	}

	/*Left*/
	.modal.left.fade .modal-dialog{
		-webkit-transition: opacity 0.3s linear, left 0.3s ease-out;
		   -moz-transition: opacity 0.3s linear, left 0.3s ease-out;
		     -o-transition: opacity 0.3s linear, left 0.3s ease-out;
		        transition: opacity 0.3s linear, left 0.3s ease-out;
	}
	
	.modal.left.fade.in .modal-dialog{
		left: 0;
	}

	.filter-container{
		text-align: right;
	}

	.checkbox-container{
		text-align: center;
	}

	.tree li {
		list-style-type:none;
		margin:0;
		/* padding:10px 5px 0 5px; */
		position:relative
	}
	.tree li::before, 
	.tree li::after {
		content:'';
		left:-20px;
		position:absolute;
		right:auto
	}
	.tree li::before {
		border-left:2px solid #000;
		bottom:50px;
		height:100%;
		top:0;
		width:1px
	}
	.tree li::after {
		border-top:2px solid #000;
		height:20px;
		top:15px;
		width:25px
	}
	.tree li span {
		-moz-border-radius:5px;
		-webkit-border-radius:5px;
		border-radius:3px;
		display:inline-block;
		padding:3px 8px;
		text-decoration:none;
		cursor:pointer;
		transition: .4s;
		color: #000;
	}

	.tree>ul>li::before,
	.tree>ul>li::after {
		border:0
	}
	.tree li:last-child::before {
		height:15px
	}

	[aria-expanded="false"] > .expanded,
	[aria-expanded="true"] > .collapsed {
		display: none;
	}

	.tree-item{
		color: #000;
		transition: .4s;
	}

	.tree-item:hover{
		color: #fff !important;
		background-color: #001F3F !important;
	}

	.selected-tree-item{
		background-color: #001F3F;
		color: #fff !important;
	}

	.general-filter-label{
		text-align: right;
	}

	.select2-container--default .select2-selection--single{
		padding: 0 !important;
		height: 25px !important;
	}

	.select2-container--default .select2-selection--single .select2-selection__arrow {
		height: 25px !important;
	}

	.filter-font{
		font-size: 9pt;
	}

	.total{
		font-size: 13pt;
	}

	@media (max-width: 575.98px) {
        .font-responsive, .responsive-item-code, .stock-ledger-table-font, .total{
			font-size: 10pt !important;
		}
		.item-class, .item-name{
			font-size: 9pt !important;
		}
		.search-img, .search-thumbnail{
			max-width: 220px !important;
		}
		.consignment-head{
			font-size: 11pt;
		}
		.wh-cell{
			width: 40% !important;
		}
		.qty-cell{
			width: 30% !important;
		}
		.badge, .consignment-name, .warehouse-table, .consignment-th{
			font-size: 8pt !important;
		}
		.pagination{
			font-size: 9pt !important;
			padding: 0 !important;
			margin: 0 auto !important;
		}
		.page-link{
			padding: 10px !important;
		}
		.category-abbr-btn{
			font-size: 16px;
		}
		.filter-container{
			text-align: left !important;
		}
		.checkbox-container{
			text-align: left !important;
		}
		.general-filter-label{
			text-align: left;
		}
		.filter-font{
			font-size: 8pt;
		}
    }
  	@media (max-width: 767.98px) {
        .font-responsive, .responsive-description, .stock-ledger-table-font, .total{
			font-size: 10pt !important;
		}
		.search-img, .search-thumbnail{
			max-width: 220px !important;
		}
		.consignment-head{
			font-size: 11pt;
		}
		.wh-cell{
			width: 40% !important;
		}
		.qty-cell{
			width: 30% !important;
		}
		.badge, .consignment-name, .warehouse-table, .consignment-th{
			font-size: 8pt !important;
		}
		.pagination{
			font-size: 9pt !important;
			padding: 0 !important;
			margin: 0 auto !important;
		}
		.page-link{
			padding: 10px !important;
		}
		.category-abbr-btn{
			font-size: 16px;
		}
		.filter-container{
			text-align: left !important;
		}
		.checkbox-container{
			text-align: left !important;
		}
		.general-filter-label{
			text-align: left;
		}
		.filter-font{
			font-size: 8pt;
		}
    }
	@media only screen and (min-device-width : 768px) and (max-device-width : 1024px) and (orientation : portrait) {
		.total{
			font-size: 10pt !important;
		}
		.modal.left .modal-dialog{
			width: min(240px, 92vw) !important;
		}
		.filter-container{
			text-align: left !important;
		}
		.checkbox-container{
			text-align: left !important;
		}
		.general-filter-label{
			text-align: left;
		}
		.filter-font{
			font-size: 8pt;
		}
	}
	@media only screen and (min-device-width : 768px) and (orientation : landscape) {
		.total{
			font-size: 10pt !important;
		}
		.filter-font{
			font-size: 8pt;
		}
	}
</style>
@endsection

@section('script')
	<script>
		$(document).ready(function (){
			if( /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini/i.test(navigator.userAgent) ) { // mobile/tablet
				$('#collapseOne').removeClass('show');
			}else{ // desktop
				$('#collapseOne').addClass('show');
			}
		});

		$(document).on('click', '#search-results-pagination a', function(event) {
			// Vue-driven search results intercept pagination via delegated click + AJAX.
			// Avoid triggering a full page reload when the Vue app is present.
			if (document.getElementById('search-results-app')) {
				return;
			}

			event.preventDefault();
			var href = $(this).attr('href') || '';
			var page = null;
			try {
				var linkUrl = href.startsWith('http') ? new URL(href) : new URL(href, window.location.origin);
				page = linkUrl.searchParams.get('page');
			} catch (_) {
				page = null;
			}
			if (!page) return;

			// Get the current URL and parameters
			var url = new URL(window.location.href);
			var params = new URLSearchParams(url.search);

			// Update the page parameter
			params.set('page', page);

			// Reload the page with the updated URL
			window.location.href = `${url.pathname}?${params.toString()}`;
		});
	</script>
@endsection	
