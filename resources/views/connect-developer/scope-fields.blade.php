@csrf
<input type="hidden" name="company" value="{{ $scope['company_id'] }}">
<input type="hidden" name="branch" value="{{ $scope['branch_id'] }}">

@if($vendorId ?? null)<input type="hidden" name="access_id" value="{{ $vendorId }}">@endif
